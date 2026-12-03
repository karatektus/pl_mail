<?php

declare(strict_types=1);

namespace App\Tests\Service\Rule;

use App\Domain\Enum\Integration\Provider;
use App\Entity\Integration\Integration;
use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\User\User;
use App\Service\Rule\FilterDescriber;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The sentence under a rule.
 *
 * It is not decoration: reading a filter back in words is how somebody catches
 * an AND that should have been an OR, because the tree looks equally correct
 * either way. A sentence that is subtly wrong is worse than none at all — it is
 * a rule the author has now verified.
 *
 * The empty-conditions case is the one that was wrong. "If this is any message"
 * read the same whether the rule covered one account or every account, which is
 * precisely the case where the account is the entire filter.
 */
final class FilterDescriberTest extends KernelTestCase
{
    private FilterDescriber $describer;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    /** One action, so the sentence has a "then" half without a label lookup. */
    private const array ARCHIVE = [['type' => 'archive']];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->describer  = $container->get(FilterDescriber::class);
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user = $this->seedUser();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAConditionIsRestatedInWords(): void
    {
        $sentence = $this->describer->describe(['subject' => 'invoice'], self::ARCHIVE, $this->user);

        self::assertStringContainsString('Subject contains invoice', $sentence);
    }

    /**
     * A pattern reads like the condition it is the pattern form of, star and
     * all (#899): the star is the part the author has to check.
     */
    public function testAPatternIsRestatedWithItsStars(): void
    {
        $sentence = $this->describer->describe(['fromDomainPattern' => '*.example.com'], self::ARCHIVE, $this->user);

        self::assertStringContainsString("Sender's domain matches *.example.com", $sentence);
    }

    /**
     * A header condition names the header as well as the value (#903). It
     * used to fall through to "label value", and a list is not a value that
     * can be printed: the sentence said "Header contains" and stopped, which
     * reads as a rule on no header at all.
     */
    public function testAHeaderConditionNamesItsHeader(): void
    {
        $contains = $this->describer->describe(['header' => ['Delivered-To', 'alias@']], self::ARCHIVE, $this->user);
        $matches  = $this->describer->describe(['headerPattern' => ['Delivered-To', 'alias-*@example.com']], self::ARCHIVE, $this->user);
        $present  = $this->describer->describe(['header' => ['X-Original-To']], self::ARCHIVE, $this->user);

        self::assertStringContainsString('Header Delivered-To contains alias@', $contains);
        self::assertStringContainsString('Header Delivered-To matches alias-*@example.com', $matches);
        self::assertStringContainsString('Has the X-Original-To header', $present);
    }

    /**
     * The distinction the sentence exists for. A group reads as "all of" or
     * "any of", and the words have to differ or the reader cannot check the
     * thing they are reading it to check.
     */
    public function testAndAndOrReadDifferently(): void
    {
        $tree = static fn (string $operator): array => [
            'operator'   => $operator,
            'conditions' => [['subject' => 'invoice'], ['from' => 'acme']],
        ];

        $and = $this->describer->describe($tree('AND'), self::ARCHIVE, $this->user);
        $or  = $this->describer->describe($tree('OR'), self::ARCHIVE, $this->user);

        self::assertStringContainsString(' and ', $and);
        self::assertStringContainsString(' or ', $or);
        self::assertNotSame($and, $or);
    }

    /** NOT over several conditions means "none of", which is not "not all of". */
    public function testNotIsSpelledOut(): void
    {
        $sentence = $this->describer->describe(
            ['operator' => 'NOT', 'conditions' => [['subject' => 'invoice'], ['from' => 'acme']]],
            self::ARCHIVE,
            $this->user,
        );

        self::assertStringContainsString('none of', mb_strtolower($sentence));
    }

    /**
     * No conditions is a rule that acts on everything it is scoped to, so the
     * sentence has to say which scope. Unscoped it is the whole mailbox;
     * scoped, the account is the subject rather than a footnote.
     */
    public function testNoConditionsSaysWhichAccount(): void
    {
        $everywhere = $this->describer->describe([], self::ARCHIVE, $this->user);
        $oneAccount = $this->describer->describe([], self::ARCHIVE, $this->user, $this->seedAccount());

        self::assertStringContainsString('any message', $everywhere);
        self::assertStringNotContainsString('you@example.test', $everywhere);

        self::assertStringContainsString('you@example.test', $oneAccount);
    }

    public function testAnAccountNarrowsASentenceThatHasConditionsToo(): void
    {
        $sentence = $this->describer->describe(
            ['subject' => 'invoice'],
            self::ARCHIVE,
            $this->user,
            $this->seedAccount(),
        );

        self::assertStringContainsString('Subject contains invoice', $sentence);
        self::assertStringContainsString('you@example.test', $sentence);
    }

    /**
     * A rule with no actions is a legitimate half-finished state in the editor
     * — the count and the sentence both render before the action is added — so
     * it has to describe itself rather than read as a complete rule.
     */
    public function testARuleWithNoActionsSaysSo(): void
    {
        $sentence = $this->describer->describe(['subject' => 'invoice'], [], $this->user);

        self::assertStringContainsString('Subject contains invoice', $sentence);
        self::assertStringContainsString('no actions', mb_strtolower($sentence));
    }

    /**
     * Two rules saving to the same connection used to read identically however
     * differently they were set up, because the folder never reached the
     * sentence — which made the folder picker impossible to check by reading.
     */
    public function testASaveActionSaysWhichFolderItLandsIn(): void
    {
        $integration = $this->seedIntegration();

        $withFolder = $this->describer->describe(
            ['subject' => 'invoice'],
            [['type' => 'saveToIntegration', 'integrationId' => $integration->id, 'folder' => 'Mail/Invoices']],
            $this->user,
        );
        $withoutFolder = $this->describer->describe(
            ['subject' => 'invoice'],
            [['type' => 'saveToIntegration', 'integrationId' => $integration->id]],
            $this->user,
        );

        self::assertStringContainsString('Home cloud', $withFolder);
        self::assertStringContainsString('Mail/Invoices', $withFolder);

        // No folder is the connection's own default, and naming a folder there
        // would be inventing one.
        self::assertStringContainsString('Home cloud', $withoutFolder);
        self::assertStringNotContainsString('Mail/Invoices', $withoutFolder);
    }

    /**
     * The sentence is how a reader checks that a "Shipping" filter files into
     * Shipping and not into the category beside it, so the name has to be the
     * category's own — and a category that has since been removed has to read as
     * removed, not as a bare number.
     */
    public function testAFilingActionNamesTheCategoryAndSaysWhenItIsGone(): void
    {
        $category       = new InboxCategory();
        $category->usr  = $this->user;
        $category->name = 'Shipping';
        $this->em->persist($category);
        $this->em->flush();

        $named = $this->describer->describe(
            ['fromDomain' => 'mondialrelay.fr'],
            [['type' => 'fileInCategory', 'categoryId' => $category->id]],
            $this->user,
        );

        self::assertStringContainsString('File in category Shipping', $named);

        $gone = $this->describer->describe(
            ['fromDomain' => 'mondialrelay.fr'],
            [['type' => 'fileInCategory', 'categoryId' => (int) $category->id + 1000]],
            $this->user,
        );

        self::assertStringContainsString('(deleted category)', $gone);
        self::assertStringNotContainsString('Shipping', $gone);
    }

    /**
     * One reader's category name must never be read out in another's sentence.
     * The id is a plain integer in the stored action, so the lookup is what
     * keeps it private.
     */
    public function testAnotherReadersCategoryIsNotNamed(): void
    {
        $stranger         = $this->seedUser();
        $theirs           = new InboxCategory();
        $theirs->usr      = $stranger;
        $theirs->name     = 'Private to them';
        $this->em->persist($theirs);
        $this->em->flush();

        $sentence = $this->describer->describe(
            [],
            [['type' => 'fileInCategory', 'categoryId' => $theirs->id]],
            $this->user,
        );

        self::assertStringContainsString('(deleted category)', $sentence);
        self::assertStringNotContainsString('Private to them', $sentence);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function seedIntegration(): Integration
    {
        $integration = new Integration($this->user, Provider::Nextcloud, 'Home cloud');

        $this->em->persist($integration);
        $this->em->flush();

        return $integration;
    }

    private function seedAccount(): Account
    {
        $account                 = new Account();
        $account->usr            = $this->user;
        $account->name           = 'Describer fixture';
        $account->email          = 'you@example.test';
        $account->username       = uniqid('describer-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'describer-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Describer';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
