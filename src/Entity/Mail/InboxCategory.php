<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\User;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One inbox tab: the only kind there is.
 *
 * UNTIL THIS CHANGED, the five Gmail categories were an enum and a tab the
 * reader made was a row beside them, in a different column, filled by a
 * different mechanism (a filter or a drag — never the assistant). That split
 * was why a reader's own tab sat empty while the assistant sorted into tabs
 * nobody wanted: the model could only answer with the enum's words.
 *
 * Now a tab IS a row, with a NAME the reader picked and a DESCRIPTION saying
 * what belongs in it. The assistant chooses between the reader's tabs by those
 * descriptions, so a tab is only ever as good as what was written beside it —
 * and adding, renaming or deleting one needs no rebuild, because the
 * vocabulary it answers in is data.
 *
 * THE GMAIL FIVE ARE ROWS TOO, seeded for every reader: they carry
 * $providerKey, which is how a Gmail account's own CATEGORY_* label and the
 * header cascade still land somewhere. A reader who deletes Promotions loses
 * the tab and its mail falls to Primary; the label itself is still on the
 * message, so a tab with the same key adopts it again.
 *
 * PRIMARY IS THE ONE TAB THAT CANNOT GO ($isPrimary). It is where everything
 * that matched nothing falls, and the tab the inbox opens on.
 *
 * A CATEGORY BELONGS TO THE USER, NOT TO AN ACCOUNT, for the reason Label does:
 * a person's "Shipping" is one tab across every mailbox they own.
 *
 * It is referenced by id from three places — Message::$ruleCategory (a filter
 * filed it), Message::$aiCategoryTab (the assistant chose it) and
 * MessageThread::$userCategory (the resolved, pinnable answer) — all ON DELETE
 * SET NULL, so the database un-files the mail when a tab goes. Pins are the one
 * thing a foreign key cannot clear; see InboxCategoryManager::remove().
 *
 * Name uniqueness per user is the service layer's job (case-insensitively), not
 * a constraint: an expression index cannot be written in Doctrine attributes
 * and would drift from the schema diff, the same trade Label documents.
 */
#[ORM\Entity(repositoryClass: InboxCategoryRepository::class)]
#[ORM\Table(name: 'inbox_category')]
// The only lookup is "this user's categories" — on every inbox render, every
// filter edit and every classification. Their order is not here: it is one
// list across all tabs, so it lives with the other sorting choices
// (CategorySorting).
#[ORM\Index(name: 'idx_inbox_category_usr', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class InboxCategory
{
    use TimestampableTrait;

    public const int NAME_MAX_LENGTH = 40;

    /**
     * The ceiling on a tab's description, in characters.
     *
     * Every described tab's text goes into the same system prompt, and that
     * prompt is read for EVERY message sorted: fifteen tabs at this cap is
     * already ~3,000 characters. Longer buys wording nobody reads and costs
     * tokens on every message in the mailbox.
     */
    public const int DESCRIPTION_MAX_LENGTH = 200;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $usr;

    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    public string $name;

    /**
     * What belongs in this tab, in the reader's own words, for the assistant.
     *
     * NULL means the assistant never chooses this tab: it is filled by a filter
     * or by dragging, which is what every tab was before descriptions existed.
     * That is also the migration — existing tabs keep working unchanged until
     * somebody writes one.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $description = null;

    /**
     * The Gmail category this tab stands for, or null for one the reader made.
     *
     * This is the whole of the built-in/custom distinction now: a tab with a
     * key is where a provider label and the header cascade land; a tab without
     * one is only ever filled by the reader or by the assistant. Values are
     * MessageCategory's, so this column is that record rather than a deployment
     * constant.
     */
    #[ORM\Column(name: 'provider_key', length: 16, nullable: true)]
    public ?string $providerKey = null;

    /**
     * The fallback tab: cannot be renamed, cannot be deleted, always drawn.
     *
     * One per reader, held by the manager rather than by a unique index — the
     * rows are few and the check is a line of PHP either way.
     */
    #[ORM\Column(name: 'is_primary', type: 'boolean', options: ['default' => false])]
    public bool $isPrimary = false;

    /** One row from the defaults every reader starts with. */
    public static function fromDefault(\App\Domain\Enum\Mail\DefaultTab $tab, User $user): self
    {
        $category              = new self();
        $category->usr         = $user;
        $category->name        = $tab->shippedName();
        $category->description = $tab->shippedDescription();
        $category->providerKey = $tab->value;
        $category->isPrimary   = $tab->isPrimary();

        return $category;
    }

    /**
     * The key this tab goes by in a URL, a JMAP id and a model's answer.
     *
     * A TAB WITH A PROVIDER KEY IS ITS ENUM WORD. The strip draws the five
     * Gmail tabs from the enum — that is what JMAP clients were already told
     * they are — and it deliberately does not draw a second copy of them from
     * their rows. So the row's key has to BE that word (`promotions`), or a
     * message filed through the row would land in a tab key nothing draws and
     * the conversation would show in no tab at all.
     *
     * Only a tab the reader made has no other name, and that one is `c<id>`.
     */
    public function tabKey(): string
    {
        if (null !== $this->providerKey) {
            return $this->providerKey;
        }

        return \App\Domain\DTO\Mail\InboxTab::CUSTOM_PREFIX . (int) $this->id;
    }
}
