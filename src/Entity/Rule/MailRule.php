<?php

declare(strict_types=1);

namespace App\Entity\Rule;

use App\Domain\Enum\Mail\RuleRunState;
use App\Domain\Trait\TimestampableTrait;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Rule\MailRule\MailRuleRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A Gmail-style filter: match incoming mail, then act on it.
 *
 * User-scoped, like Label. An optional account narrows a rule to one mailbox;
 * null means every account. Because labels are user-scoped too, a rule that
 * applies a label needs no per-account resolution — that ambiguity disappeared
 * with LabelBinding.
 *
 * Conditions are stored in the same AST the JMAP Email/query filter uses, so
 * ONE stored rule has two execution modes that cannot disagree:
 *   - EmailFilterEvaluator  → boolean against a hydrated Message (incoming)
 *   - EmailFilterCompiler   → SQL (apply the rule to existing mail)
 * FilterVocabulary defines the subset both provably implement identically.
 *
 * jsonb rather than json (the default elsewhere in this app) so the conditions
 * can be queried and indexed later without a cast — the precedent is
 * Account::$settings.
 */
#[ORM\Entity(repositoryClass: MailRuleRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'mail_rule')]
#[ORM\Index(name: 'idx_mail_rule_usr', columns: ['usr_id'])]
class MailRule
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /**
     * The person whose rule this is; null on a shared mailbox's own rule
     * (#1016), which belongs to its $account instead.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?User $usr = null;

    #[ORM\Column(length: 255)]
    public ?string $name = null;

    /**
     * Null means "every account". Set, and the engine skips messages belonging
     * to any other account. On a mailbox's own rule, the mailbox.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Account $account = null;

    /**
     * A FilterOperator/FilterCondition tree. Validated by FilterAstValidator
     * before it is ever stored — it feeds a SQL compiler, so the shape is
     * never trusted from the client.
     *
     * @var array<string,mixed>
     */
    #[ORM\Column(type: Types::JSONB, options: ['default' => '{}'])]
    public array $conditions = [];

    /**
     * The person's rule this mailbox's rule was copied from (#1347), while the
     * two still say the same thing.
     *
     * A rule for every account belongs to its author and runs nowhere itself
     * once each of their mailboxes owns its labels: each mailbox runs its own
     * copy (MailboxRules). The link is what keeps the copies one filter, so an
     * edit by the author can reach all of them and the filter list can show
     * them as one. Set null, not cascaded, when the person's rule goes: the
     * mailbox's copy is the mailbox's and stays.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?self $template = null;

    /**
     * @var list<array<string,mixed>> list of {type, ...}
     */
    #[ORM\Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $actions = [];

    #[ORM\Column(options: ['default' => true])]
    public bool $isEnabled = true;

    /** Rules run in this order; ties break on id. */
    #[ORM\Column(options: ['default' => 0])]
    public int $sortOrder = 0;

    /** Stop evaluating further rules once this one has matched. */
    #[ORM\Column(options: ['default' => false])]
    public bool $stopProcessing = false;

    /**
     * Progress of "apply to existing mail", persisted so it survives a reload.
     *
     * A run can take minutes over a large mailbox, and the person who started
     * it will close the tab. Keeping this on the row means the answer to "is it
     * done?" is whatever the page renders, on any device, at any later time —
     * Mercure only tells an open page to look again.
     */
    #[ORM\Column(length: 16, enumType: RuleRunState::class, options: ['default' => 'idle'])]
    public RuleRunState $runState = RuleRunState::Idle;

    /** Messages acted on so far in the current or last run. */
    #[ORM\Column(options: ['default' => 0])]
    public int $runProcessed = 0;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $runStartedAt = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $runFinishedAt = null;

    /** A shared mailbox's own rule (#1016), run on its mail and edited by Manage. */
    public bool $ofMailbox {
        get => null === $this->usr;
    }

    /**
     * Whose things the rule acts with: categories, integrations, system
     * labels. Its author, or the owner of the mailbox whose rule it is.
     */
    public ?User $actingUser {
        get => $this->usr ?? $this->account?->usr;
    }

    /**
     * True when this rule should be considered for a message of $account.
     *
     * A person's rule never on a mailbox that owns its labels: that one runs
     * its own rules, the person's copies among them (#1347).
     */
    public function appliesTo(Account $account): bool
    {
        if (null !== $this->usr && true === $account->ownsLabels) {
            return false;
        }

        return null === $this->account || $this->account === $account;
    }
}
