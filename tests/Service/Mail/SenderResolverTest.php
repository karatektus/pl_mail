<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\SendPermission;
use App\Service\Mail\SenderResolver;
use App\Service\Mail\SharedMailboxPreferences;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Reading the From selector's token back.
 *
 * The token names an account id, and it arrives from the browser — so most of
 * these are about refusing one rather than parsing it. A token that resolves is
 * an address the mail goes out as; a token that does not must leave the caller
 * on its own fallback rather than on somebody else's account.
 */
final class SenderResolverTest extends TestCase
{
    private const int ACCOUNT_ID = 7;

    private SenderResolver $resolver;
    private User $user;

    /** The one account the stubbed repository knows about, if any. */
    private ?Account $stored = null;

    protected function setUp(): void
    {
        $accounts = $this->createStub(AccountRepository::class);
        $accounts->method('find')->willReturnCallback(
            fn (mixed $id): ?Account => self::ACCOUNT_ID === $id ? $this->stored : null,
        );

        $this->resolver = new SenderResolver($accounts, $this->permission());
        $this->user     = new User();
    }

    /**
     * Nobody shares anything here: the users have no ids, so MailboxAccess
     * gives everybody but the owner no rights (SharedMailboxSendingTest has
     * the members).
     */
    private function permission(): SendPermission
    {
        $access = new MailboxAccess($this->createStub(AccountAccessRepository::class));

        return new SendPermission($access, new SharedMailboxPreferences(
            $this->createStub(SharedMailboxPreferenceRepository::class),
            $access,
            $this->createStub(EntityManagerInterface::class),
        ));
    }

    public function testATokenNamesTheAccountAndTheAddressPickedFromIt(): void
    {
        $account = $this->account();

        self::assertSame($account, $this->resolver->accountFor('7|alias@example.test', $this->user));
        self::assertSame(
            'alias@example.test',
            $this->resolver->addressFor('7|alias@example.test', $account, $this->user),
        );
    }

    /**
     * A third part is one of the address's other names (#764), not more of
     * the address: an alias row or a mail server takes no `|` in an address,
     * and a name may hold any number of them, since only the first two
     * separate anything.
     */
    public function testAThirdPartIsANameAndNotPartOfTheAddress(): void
    {
        $account = $this->account();

        self::assertSame(
            'alias@example.test',
            $this->resolver->addressFor('7|alias@example.test|Sales | EMEA', $account, $this->user),
        );
    }

    public function testAnAccountBelongingToSomebodyElseIsRefused(): void
    {
        $account      = $this->account();
        $account->usr = new User();

        self::assertNull($this->resolver->accountFor('7|alias@example.test', $this->user));
    }

    /**
     * Switching sending off must take effect on the window that was already
     * open, which is the one place a stale token can still be submitted.
     */
    public function testAnAccountWhoseSendingIsOffIsRefused(): void
    {
        $account              = $this->account();
        $account->sendEnabled = false;

        self::assertNull($this->resolver->accountFor('7|alias@example.test', $this->user));
    }

    /**
     * Receiving is not the question (#628): an SMTP relay has no mailbox to
     * receive from and is a sender all the same. Asking the mail switch here,
     * as this did while there was one switch, refused every send from it.
     */
    public function testAnAccountThatOnlySendsIsASender(): void
    {
        $account              = $this->account();
        $account->mailEnabled = false;

        self::assertSame($account, $this->resolver->accountFor('7|alias@example.test', $this->user));
    }

    public function testAnUnknownAccountIsRefused(): void
    {
        self::assertNull($this->resolver->accountFor('7|alias@example.test', $this->user));
    }

    /**
     * Anything that is not a token is not looked up at all — a stray form value
     * must not become an account lookup, let alone a match.
     */
    public function testSomethingThatIsNotATokenIsNotEvenLookedUp(): void
    {
        $accounts = $this->createMock(AccountRepository::class);
        $accounts->expects(self::never())->method('find');

        $resolver = new SenderResolver($accounts, $this->permission());

        self::assertNull($resolver->accountFor('not-a-token', $this->user));
        self::assertNull($resolver->accountFor(null, $this->user));
        self::assertNull($resolver->accountFor(42, $this->user));
    }

    /**
     * An alias of one account is not an address of another, so a token that
     * settled on a different account than the caller did falls back to that
     * account's own address rather than sending as somebody else.
     */
    public function testATokenForAnotherAccountDoesNotSupplyThisOnesFromAddress(): void
    {
        $this->account();

        $other        = new Account();
        $other->usr   = $this->user;
        $other->email = 'other@example.test';

        self::assertSame(
            'other@example.test',
            $this->resolver->addressFor('7|alias@example.test', $other, $this->user),
        );
    }

    public function testWithoutAUsableTokenTheAccountsOwnAddressIsUsed(): void
    {
        $account = $this->account();

        self::assertSame('me@example.test', $this->resolver->addressFor(null, $account, $this->user));
        self::assertSame('me@example.test', $this->resolver->addressFor('', $account, $this->user));
    }

    public function testTheTokenAFreshWindowIsPreSelectedWithNamesTheAccountsOwnAddress(): void
    {
        $account = $this->account();

        self::assertStringEndsWith('|me@example.test', $this->resolver->token($account));
    }

    // ── the token a draft's window opens on ──────────────────────────────────

    public function testADraftOpensOnTheAddressItAlreadyGoesOutFrom(): void
    {
        $account = $this->account();
        $account->addAlias(new EmailAlias($account, 'me@example.test', EmailAliasSource::Manual, EmailAliasStatus::Primary));
        $account->addAlias(new EmailAlias($account, 'sales@example.test', EmailAliasSource::Manual, EmailAliasStatus::Active));

        // The fixture account was never persisted, so its id reads as 0.
        self::assertSame('0|sales@example.test', $this->resolver->tokenFor($this->draft($account, 'Sales@Example.test'), $account));
    }

    public function testADraftFromACatchAllAddressOpensOnThatAddress(): void
    {
        $account                  = $this->account();
        $account->catchAllDomains = ['shop.test'];

        self::assertSame('0|yo@shop.test', $this->resolver->tokenFor($this->draft($account, 'yo@shop.test'), $account));
    }

    /** An alias disabled since the draft was written is not an option any more. */
    public function testADraftFromAnAddressTheAccountNoLongerSendsAsOpensOnThePrimary(): void
    {
        $account = $this->account();
        $account->addAlias(new EmailAlias($account, 'me@example.test', EmailAliasSource::Manual, EmailAliasStatus::Primary));
        $account->addAlias(new EmailAlias($account, 'old@example.test', EmailAliasSource::Manual, EmailAliasStatus::Inactive));

        self::assertSame($this->resolver->token($account), $this->resolver->tokenFor($this->draft($account, 'old@example.test'), $account));
        self::assertSame($this->resolver->token($account), $this->resolver->tokenFor($this->draft($account, null), $account));
    }

    /**
     * An account with no alias rows offers its email as typed, and the From
     * selector keys that option by exactly that spelling. A draft of it has to
     * reopen on the same token, or the window opens with no From and the send
     * is refused.
     */
    public function testADraftOfAnAccountWithoutAliasesOpensOnItsAddressAsTheAccountSpellsIt(): void
    {
        $account        = $this->account();
        $account->email = 'Jane.Doe@Example.test';

        self::assertSame(
            $this->resolver->token($account),
            $this->resolver->tokenFor($this->draft($account, 'jane.doe@example.test'), $account),
        );
        self::assertSame('0|Jane.Doe@Example.test', $this->resolver->token($account));
    }

    private function draft(Account $account, ?string $from): Message
    {
        $draft              = new Message();
        $draft->account     = $account;
        $draft->fromAddress = $from;

        return $draft;
    }

    private function account(): Account
    {
        $account              = new Account();
        $account->usr         = $this->user;
        $account->email       = 'me@example.test';
        $account->mailEnabled = true;
        $account->sendEnabled = true;

        $this->stored = $account;

        return $account;
    }
}
