<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\Message;
use App\Service\Mail\DefaultReplyToProvider;
use PHPUnit\Framework\TestCase;

/**
 * The default Reply-To (#1237): where replies to one sending address go, and
 * what putting that on a draft may and may not do.
 *
 * The two levels are the default Bcc's: an alias whose key holds an EMPTY list
 * has no Reply-To, which is not the same as an alias with no key, which takes
 * the account's.
 */
final class DefaultReplyToProviderTest extends TestCase
{
    private DefaultReplyToProvider $replyTo;

    protected function setUp(): void
    {
        $this->replyTo = new DefaultReplyToProvider();
    }

    // ── the two levels ───────────────────────────────────────────────────────

    public function testAnAddressWithNoListOfItsOwnTakesTheAccounts(): void
    {
        $account = $this->account();
        $this->alias($account, 'team@example.test');
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);

        self::assertSame(['me@example.test'], $this->replyTo->addressesFor($account, 'team@example.test'));
        self::assertSame(['me@example.test'], $this->replyTo->addressesFor($account, 'work@example.test'));
    }

    public function testAnAddressWithItsOwnListOverridesTheAccounts(): void
    {
        $account = $this->account();
        $alias   = $this->alias($account, 'team@example.test');

        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $account->setSetting(Account::defaultReplyToAliasSetting((int) $alias->id), ['ann@example.test', 'bob@example.test']);

        self::assertSame(['ann@example.test', 'bob@example.test'], $this->replyTo->addressesFor($account, 'team@example.test'));
    }

    public function testAnAddressThatSaysNoneHasNoReplyToOnAnAccountThatDoes(): void
    {
        $account = $this->account();
        $alias   = $this->alias($account, 'team@example.test');

        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $account->setSetting(Account::defaultReplyToAliasSetting((int) $alias->id), []);

        self::assertSame([], $this->replyTo->addressesFor($account, 'team@example.test'));
    }

    /** A Reply-To naming the From address changes nothing, so it is not set. */
    public function testAnAddressNeverRepliesToItself(): void
    {
        $account = $this->account();
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['WORK@example.test', 'me@example.test']);

        self::assertSame(['me@example.test'], $this->replyTo->addressesFor($account, 'work@example.test'));
    }

    public function testAStoredValueIsReadDefensively(): void
    {
        $account = $this->account();
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['not an address', 'Me@Example.test', 'me@example.test', 42]);

        self::assertSame(['me@example.test'], $this->replyTo->addressesFor($account, 'work@example.test'));
    }

    // ── on a draft ───────────────────────────────────────────────────────────

    public function testTheListIsPutOnTheDraft(): void
    {
        $account = $this->account();
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);

        $draft = new Message();

        $this->replyTo->applyTo($draft, $account, 'work@example.test');

        self::assertSame([['name' => null, 'address' => 'me@example.test']], $draft->replyToAddresses);
    }

    /**
     * Set whole: a Reply-To the draft brought is the one meant, and mixing
     * the default into it would send answers to both.
     */
    public function testADraftThatHasAReplyToKeepsIt(): void
    {
        $account = $this->account();
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);

        $draft                   = new Message();
        $draft->replyToAddresses = [['name' => 'Ann', 'address' => 'ann@example.test']];

        $this->replyTo->applyTo($draft, $account, 'work@example.test');

        self::assertSame([['name' => 'Ann', 'address' => 'ann@example.test']], $draft->replyToAddresses);
    }

    public function testNoListLeavesTheDraftWithoutAReplyTo(): void
    {
        $draft = new Message();

        $this->replyTo->applyTo($draft, $this->account(), 'work@example.test');

        self::assertNull($draft->replyToAddresses);
    }

    // ── the map the compose window hands the browser ─────────────────────────

    public function testTheTokenMapIsKeyedTheWayTheFromSelectorIs(): void
    {
        $account = $this->account();
        $alias   = $this->alias($account, 'team@example.test');

        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $account->setSetting(Account::defaultReplyToAliasSetting((int) $alias->id), []);

        $map = $this->replyTo->tokenMap([$account]);

        self::assertSame(['me@example.test'], $map['7|work@example.test'] ?? null);
        self::assertSame([], $map['7|team@example.test'] ?? null);
    }

    public function testACatchAllAccountHasAWildcardEntry(): void
    {
        $account = $this->account();
        $account->setSetting(Account::SETTING_CATCH_ALL_DOMAINS, ['example.test']);
        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@elsewhere.test']);

        self::assertSame(['me@elsewhere.test'], $this->replyTo->tokenMap([$account])['7|*'] ?? null);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function account(): Account
    {
        $account = new Account();

        $this->setId($account, 7);
        $account->email       = 'work@example.test';
        $account->mailEnabled = true;

        $this->alias($account, 'work@example.test', EmailAliasStatus::Primary, 1);

        return $account;
    }

    private function alias(
        Account          $account,
        string           $address,
        EmailAliasStatus $status = EmailAliasStatus::Active,
        int              $id = 2,
    ): EmailAlias {
        $alias = new EmailAlias($account, $address, EmailAliasSource::Manual, $status);

        $this->setId($alias, $id);
        $account->addAlias($alias);

        return $alias;
    }

    private function setId(object $entity, int $id): void
    {
        $property = new \ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
