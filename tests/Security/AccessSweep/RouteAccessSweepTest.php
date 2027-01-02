<?php

declare(strict_types=1);

namespace App\Tests\Security\AccessSweep;

use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Calendar\CalendarShareLink;
use App\Entity\Contacts\Contact;
use App\Entity\Contacts\ContactMergeRecord;
use App\Entity\Integration\Integration;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\Rule\MailRule;
use App\Entity\Task\Task;
use App\Entity\Task\TaskAttachment;
use App\Entity\Task\TaskList;
use App\Entity\Template\MailTemplate;
use App\Entity\Template\TemplateFolder;
use App\Entity\User\ApiToken;
use App\Entity\User\PushSubscription;
use App\Entity\User\TrustedDevice;
use App\Entity\User\User;
use App\Service\System\InstanceSwitches;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Every route that names something by id refuses whoever may not reach it
 * (#1091).
 *
 * Each feature has its own negative tests; this one asks every route at once,
 * read from the router, so a new route is either covered or fails here until
 * somebody says what its parameters name. Alice owns one of everything — a
 * shared mailbox with mail, labels, folders, calendars, tasks, contacts, keys,
 * devices, links — and three people ask for each of her things by id:
 *
 * - **a stranger**, signed in, with no access: every route must answer 403 or
 *   404;
 * - **an administrator** with no access to the mailbox: the same, outside the
 *   admin pages, which are theirs (admin is not a way into somebody's mail);
 * - **a member with Read only** on Alice's mailbox: every route that changes
 *   something must refuse, unless it is listed in READER_MAY_WRITE with why.
 *
 * CSRF is accepted for everyone here, so what refuses is the access check and
 * not a missing token. A refusal is 403 or 404 only: a 400 or 422 means the
 * request was judged before the person was, and is a failure until a route is
 * listed in REFUSED_OTHERWISE with why that is no leak.
 *
 * One request per route and person, in one transaction, and every failure is
 * reported together rather than the first.
 */
#[IgnoreDeprecations('RunCommandMessage" to the "maintenance" transport is deprecated')]
final class RouteAccessSweepTest extends WebTestCase
{
    use SeedsAlice;

    /**
     * Routes whose parameters name nothing of Alice's, with why. Token routes
     * are reached by whoever holds the token (that is what a token is for);
     * branding and keys are public; the rest name the caller's own things.
     */
    private const array NOT_ABOUT_ALICE = [
        'ux_autocomplete'                 => 'Symfony UX autocomplete, by form field alias',
        'app_wkd_direct_key'              => 'public key directory',
        'app_wkd_advanced_key'            => 'public key directory',
        'app_wkd_advanced_policy'         => 'public key directory',
        'app_libravatar'                  => 'public avatar server',
        'app_booking_show'                => 'public booking page, by token',
        'app_booking_book'                => 'public booking page, by token',
        'app_booking_booked'              => 'public booking page, by token',
        'app_shared_calendar_ics'         => 'public calendar link, by token',
        'app_shared_calendar_show'        => 'public calendar link, by token',
        'app_password_set'                => 'password link, by token',
        'app_branding_custom_app_icon'    => 'branding',
        'app_branding_app_icon'           => 'branding',
        'app_branding_bleed'              => 'branding',
        'app_branding_favicon'            => 'branding',
        'app_branding_icon'               => 'branding',
        'app_branding_logo'               => 'branding',
        'app_branding_custom_manifest'    => 'branding',
        'app_branding_manifest'           => 'branding',
        'app_branding_custom'             => 'branding',
        'app_oauth_connect'               => 'starts the caller\'s own sign-in',
        'app_integration_oauth_connect'   => 'starts the caller\'s own sign-in, by provider',
        'app_integration_oauth_callback'  => 'the caller\'s own sign-in coming back, by provider',
        'app_settings_integrations_browser_login_start' => 'starts the caller\'s own sign-in, by provider',
        'app_settings_integrations_connect' => 'the caller\'s own connection, by provider',
        'app_onboarding_step'             => 'the caller\'s own onboarding, by step',
        'app_onboarding_skip'             => 'the caller\'s own onboarding, by step',
        'app_oauth_callback'              => 'the caller\'s own sign-in coming back',
        'app_calendar_view'               => 'a view and a date of the caller\'s own calendar',
        'app_settings_page'               => 'a settings page name',
        'app_mail_label_path'             => 'looked up among the caller\'s own labels by path',
        'app_layout_workspace_redraw'     => 'a workspace of the caller\'s own settings',
        'app_web_push_status'             => 'looked up among the caller\'s own devices',
        'app_appearance_background_show'  => 'the caller\'s own background file',
        'app_appearance_font_show'        => 'the caller\'s own font file, served only under the name on their own row',
        'app_custom_css_show'             => 'the caller\'s own CSS, whatever version is asked for',
        'app_settings_profile_avatar'     => 'the caller\'s own avatar file',
        'app_settings_profile_signature'  => 'the caller\'s own signature image',
        'app_settings_integrations_browser_login_poll' => 'the caller\'s own pending sign-in, by its random id',
        'app_status_undo_run'             => 'the caller\'s own undo token',
        'app_mail_inline_attachment'      => 'anonymous by design: the HMAC signature InlineAttachmentLinker mints for a reader is the authorisation',
        'app_preview_page'                => 'anonymous by design: the signed grant AttachmentPreview/get mints names the user, who is checked against the mailbox on every request',
        'app_preview_image'               => 'anonymous by design: the same grant as app_preview_page',
        'app_status_bulk_run'             => 'ids come in the body; covered by the list checks',
        'app_sender_picture'              => 'sender pictures are by sender, for everyone signed in',
        'app_jmap_sender_picture'         => 'sender pictures are by sender, for everyone signed in',
        'app_jmap_push'                   => 'provider webhook, by the subscription\'s secret token',
        'app_admin_policy_clear'          => 'admin',
        'app_admin_ai_backfill'           => 'admin',
        'app_admin_backfills_count'       => 'admin',
        'app_admin_backfills_run'         => 'admin',
        'app_admin_failed_delete'         => 'admin',
        'app_admin_failed_retry'          => 'admin',
        'app_admin_reset_run'             => 'admin',
        'app_admin_system_run'            => 'admin',
        'app_admin_sign_in_form_create'   => 'admin',
        'app_admin_templates_preset_edit' => 'admin',
        'app_admin_templates_preset_save' => 'admin',
    ];

    /** JMAP and DAV answer bearer and basic credentials, not the web session: JmapAccessSweepTest. */
    private const array OTHER_SIGN_IN = ['/jmap/', '/caldav', '/carddav', '/.well-known/ca', '/dav/'];

    /**
     * What a scalar parameter names, by route. A key of $this->things, a list
     * of them (one request each), or '=value' for a literal.
     *
     * @var array<string, array<string, string|list<string>>>
     */
    private const array SCALARS = [
        'app_alias_delete'                       => ['aliasId' => 'alias'],
        'app_alias_name'                         => ['aliasId' => 'alias'],
        'app_alias_other_name'                   => ['aliasId' => 'alias'],
        'app_alias_primary'                      => ['aliasId' => 'alias'],
        'app_alias_status'                       => ['aliasId' => 'alias'],
        'app_compose_defaults_bcc_alias'         => ['aliasId' => 'alias'],
        'app_compose_defaults_exception_remove'  => ['aliasId' => 'alias'],
        'app_compose_defaults_read_receipt_alias'=> ['aliasId' => 'alias'],
        'app_compose_defaults_reply_to_alias'    => ['aliasId' => 'alias'],
        'app_compose_draft_exists'               => ['id' => 'message'],
        'app_signature_alias'                    => ['aliasId' => 'alias'],
        'app_account_service'                    => ['service' => '=mail'],
        'app_settings_categories_adopt'          => ['key' => '=c1'],
        'app_admin_insight_reports_delete'       => ['kind' => '=category', 'id' => '=1'],
        'app_admin_insight_reports_handled'      => ['kind' => '=category', 'id' => '=1'],
        'app_admin_templates_delete'             => ['id' => 'template'],
        'app_admin_templates_edit'               => ['id' => 'template'],
        'app_contact_keys_certificate_accept'    => ['id' => 'certificate'],
        'app_contact_keys_certificate_remove'    => ['id' => 'certificate'],
        'app_contact_keys_accept'                => ['id' => 'contactKey'],
        'app_contact_keys_pin'                   => ['id' => 'contactKey'],
        'app_contact_keys_preferences'           => ['id' => 'contactKey'],
        'app_contact_keys_remove'                => ['id' => 'contactKey'],
        'app_contact_keys_unpin'                 => ['id' => 'contactKey'],
        'app_contacts_from_mail_attach'          => ['id' => 'contact'],
        'app_contacts_merge_undo'                => ['recordId' => 'merge'],
        'app_contacts_show'                      => ['id' => 'contact'],
        'app_contacts_update'                    => ['id' => 'contact'],
        'app_contacts_ai_suggest'                => ['id' => 'contact'],
        'app_contacts_delete'                    => ['id' => 'contact'],
        'app_contacts_edit'                      => ['id' => 'contact'],
        'app_contacts_photo_show'                => ['id' => 'contact'],
        'app_contacts_photo'                     => ['id' => 'contact'],
        'app_contacts_photo_remove'              => ['id' => 'contact'],
        'app_keyring_address_key_compromised'    => ['id' => 'addressKey'],
        'app_keyring_address_key_primary'        => ['id' => 'addressKey'],
        'app_keyring_address_key_publication'    => ['id' => 'addressKey'],
        'app_keyring_address_key_publish'        => ['id' => 'addressKey'],
        'app_keyring_copy_remove'                => ['id' => 'keyCopy'],
        'app_keyring_copy_used'                  => ['id' => 'keyCopy'],
        'app_keyring_smime_remove'               => ['id' => 'smime'],
        'app_keyring_user_key_rewrap'            => ['id' => 'userKey'],
        'app_mail_inbox'                         => ['inbox' => 'unifiedInbox'],
        'app_api_token_revoke'                   => ['id' => 'apiToken'],
        'app_settings_calendar_caldav_disconnect'=> ['id' => 'calDav'],
        'app_settings_calendar_subscribe'        => ['kind' => '=account', 'id' => 'account'],
        'app_settings_calendar_toggle_shared'    => ['id' => 'calendar'],
        'app_settings_calendar_toggle_shared_soon' => ['id' => 'calendar'],
        'app_settings_contacts_sync'             => ['id' => 'addressBook'],
        'app_settings_contacts_carddav_disconnect' => ['id' => 'cardDav'],
        'app_settings_contacts_subscribe_account'=> ['id' => 'account'],
        'app_settings_contacts_subscribe'        => ['id' => 'cardDav'],
        'app_settings_images_senders_remove'     => ['id' => 'trustedSender'],
        'app_settings_as_sent_remove'            => ['id' => 'asSentSender'],
        'app_settings_inboxes_update'            => ['id' => 'unifiedInbox'],
        'app_settings_inboxes_account'           => ['id' => 'unifiedInbox'],
        'app_settings_inboxes_delete'            => ['id' => 'unifiedInbox'],
        'app_push_device_remove'                 => ['id' => 'pushDevice'],
        'app_two_factor_revoke_device'           => ['id' => 'trustedDevice'],
        'app_settings_sharing_booking_delete'    => ['id' => 'bookingPage'],
        'app_settings_sharing_booking_edit'      => ['id' => 'bookingPage'],
        'app_settings_sharing_booking_regenerate'=> ['id' => 'bookingPage'],
        'app_settings_sharing_booking_toggle'    => ['id' => 'bookingPage'],
        'app_settings_sharing_link_delete'       => ['id' => 'shareLink'],
        'app_settings_sharing_link_edit'         => ['id' => 'shareLink'],
        'app_settings_sharing_link_regenerate'   => ['id' => 'shareLink'],
        'app_settings_sharing_link_revoke'       => ['id' => 'shareLink'],
        'app_status_spam_report'                 => ['id' => 'thread'],
        'app_status_spam_menu'                   => ['id' => 'thread'],
        'app_status_archive'                     => ['type' => ['=thread', '=message']],
        'app_status_label'                       => ['type' => ['=thread', '=message']],
        'app_status_pin'                         => ['type' => ['=thread', '=message']],
        'app_status_purge'                       => ['type' => ['=thread', '=message']],
        'app_status_mark_read'                   => ['type' => ['=thread', '=message']],
        'app_status_restore'                     => ['type' => ['=thread', '=message']],
        'app_status_snooze'                      => ['type' => ['=thread', '=message']],
        'app_status_star'                        => ['type' => ['=thread', '=message']],
        'app_status_trash'                       => ['type' => ['=thread', '=message']],
        'app_tasks_subscribe_source'             => ['kind' => '=account', 'id' => 'account'],
    ];

    /** The thing an entity-typed controller argument names. */
    private const array BY_CLASS = [
        Account::class         => 'account',
        Message::class         => 'message',
        MessagePart::class     => 'part',
        MessageThread::class   => 'thread',
        Label::class           => 'label',
        Mailbox::class         => 'mailbox',
        Calendar::class        => 'calendar',
        CalendarEvent::class   => 'event',
        TaskList::class        => 'taskList',
        Task::class            => 'task',
        TaskAttachment::class  => 'taskAttachment',
        MailTemplate::class    => 'template',
        TemplateFolder::class  => 'templateFolder',
        MailRule::class        => 'rule',
        InboxCategory::class   => 'category',
        Integration::class     => 'integration',
        User::class            => 'alice',
        AccountAccess::class   => 'accessRow',
        \App\Entity\Insight\MailInsight::class => 'insight',
    ];

    /**
     * Writes a Read-only member may make on Alice's mailbox, with why: their
     * own view of it, which changes nothing anybody else sees.
     *
     * @var array<string, string>
     */
    private const array READER_MAY_WRITE = [
        'app_shared_mailbox_edit'   => 'their own name, colour, sender name and signature for it (#1081)',
        'app_shared_mailbox_hidden' => 'hiding it from their own sidebar',
        'app_shared_mailbox_inbox'  => 'which of their own inboxes lists it',
        'app_shared_mailbox_labels' => 'whether its labels join their own merged label list (#1347)',
        'app_shared_mailbox_move'   => 'its place in their own sidebar',
        'app_compose_mail_sent'     => 'writes nothing: a POST only so no cache replays it; guarded by Read',
        'app_thread_presence'       => 'saying they are looking at it, which Read allows (#980)',
        'app_settings_calendar_toggle_shared'      => 'showing or hiding its calendar in their own calendar (#982)',
        'app_settings_calendar_toggle_shared_soon' => 'its calendar in their own Happening soon (#1029)',
        'app_mail_images_keep'             => 'whether this message\'s images load for them (#1188)',
        'app_mail_images_unkeep'           => 'the same, taken back',
        'app_mail_images_trust'            => 'their own list of senders whose images load',
        'app_mail_images_trust_domain'     => 'their own list of senders whose images load',
        'app_mail_images_distrust'         => 'their own list of senders whose images load',
        'app_mail_as_sent_message'         => 'whether this message is dark for them (#1188)',
        'app_mail_as_sent_remember'        => 'their own list of senders shown as sent (#1181)',
        'app_mail_as_sent_remember_domain' => 'their own list of senders shown as sent (#1181)',
        'app_mail_as_sent_forget'          => 'their own list of senders shown as sent (#1181)',
        'app_contact_keys_message_smime_signer' => 'keeps the signer\'s certificate for the mailbox; Read is enough by design',
    ];

    /**
     * Routes that refuse with something other than 403/404, with why it is
     * no leak.
     *
     * @var array<string, string>
     */
    private const array REFUSED_OTHERWISE = [
        // Scoped to the caller by lookup (findOneForUser and the like): an id
        // of Alice's finds nothing, and the answer is the caller's own list.
        // The row check at the end proves hers stayed.
        'app_keyring_address_key_primary'     => 'Keyring::makePrimary looks among the caller\'s keys; 422 "no such key"',
        'app_keyring_address_key_compromised' => 'Keyring looks among the caller\'s keys; 422',
        'app_keyring_address_key_publish'     => 'KeyPublishing looks among the caller\'s keys; 422',
        'app_keyring_address_key_publication' => 'KeyPublishing looks among the caller\'s keys; 422',
        'app_keyring_user_key_rewrap'         => 'Keyring::rewrap looks among the caller\'s keys; 422',
        'app_keyring_copy_remove'             => 'Keyring::removeCopy looks among the caller\'s copies; 422',
        'app_keyring_copy_used'               => 'Keyring::touchCopy does nothing for a copy not the caller\'s; answers the caller\'s keyring',
        'app_keyring_smime_remove'            => 'SmimeCertificates::remove looks among the caller\'s; 422',
        'app_settings_images_senders_remove'  => 'SenderExceptionRepository::removeEntry deletes only the caller\'s; back to their card',
        'app_settings_as_sent_remove'         => 'SenderExceptionRepository::removeEntry deletes only the caller\'s; back to their card',
    ];

    /**
     * Read routes even Alice gets a 404 from with this fixture, with why.
     *
     * @var array<string, string>
     */
    private const array OWNER_MAY_NOT_SEE = [
        'app_contacts_photo_show' => 'readableContact() is its first line; the 404 after it is the fixture having no photo file',
        'app_shared_mailbox_edit' => 'a member\'s own form for a mailbox shared with them; its owner has Settings → Accounts',
        'app_settings_categories_adopt' => 'a shared mailbox\'s tab made one\'s own (#1096); nothing is shared with Alice, so she has no such tab',
        'app_account_share_access' => 'sharing one\'s own mailbox (#1094); Alice\'s is managed, which an administrator shares instead',
        'app_mailbox_access'      => 'the access editor of an organisation mailbox (#1092), for those who manage it; Alice\'s is hers, and only an administrator edits its list',
    ];

    /**
     * Admin pages outside /admin that an administrator reaches for any
     * mailbox, with why.
     *
     * @var array<string, string>
     */
    private const array ADMIN_MAY = [
        'app_mailbox_activity'      => 'the activity log of a managed mailbox is the admin\'s to read (#980, admin.md "Activity")',
        'app_mailbox_access'        => 'the access editor of a managed mailbox, which an administrator shares from Admin → Mailboxes (#597); the same editor at /mailbox/ for organisation mailboxes (#1092)',
        'app_mailbox_access_add'    => 'the access editor of a managed mailbox, which an administrator shares from Admin → Mailboxes (#597); the same editor at /mailbox/ for organisation mailboxes (#1092)',
        'app_mailbox_access_update' => 'the access editor of a managed mailbox, which an administrator shares from Admin → Mailboxes (#597); the same editor at /mailbox/ for organisation mailboxes (#1092)',
        'app_mailbox_access_remove' => 'the access editor of a managed mailbox, which an administrator shares from Admin → Mailboxes (#597); the same editor at /mailbox/ for organisation mailboxes (#1092)',
    ];



    protected static function getKernelClass(): string
    {
        return SweepKernel::class;
    }

    /** Every page that lists, searches, counts or suggests across accounts. */
    private const array LISTS = [
        '/mail/inbox', '/mail/all', '/mail/archive', '/mail/drafts', '/mail/sent', '/mail/snoozed', '/mail/spam',
        '/mail/starred', '/mail/trash', '/mail/unread', '/mail/search?q=Alice', '/mail/search/suggest?q=Alice',
        '/mail/sidebar/counts', '/mail/decrypted/pending', '/labels/lists', '/layout/sidebar', '/calendar',
        '/calendar/pane', '/calendar/soon', '/tasks', '/tasks/completed', '/tasks/lists', '/contacts',
        '/contacts/autocomplete?query=Alice', '/contacts/autocomplete/recipients?query=Alice', '/contacts/duplicates',
        '/contacts/export.csv', '/contacts/export.vcf', '/insights/pane', '/compose/new', '/compose/templates/panel',
    ];

    /** A few of those that list Alice's things to Alice. */
    private const array LISTS_ALICE_SEES = ['/mail/inbox', '/mail/search?q=Alice', '/tasks', '/contacts'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;


    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->followRedirects(false);

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);


        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testNobodyReachesAlicesThingsWithoutAccess(): void
    {
        $this->seedAlice();
        $stranger = $this->person('stranger', ['ROLE_USER']);
        $admin    = $this->person('admin', ['ROLE_USER', 'ROLE_ADMIN']);
        $reader   = $this->person('reader', ['ROLE_USER']);
        $this->share($reader, MailRight::Read);

        $before     = $this->fingerprints();
        $requests   = $this->requests();
        $failures   = [];
        $strangers  = [];
        $unclassed  = array_filter($requests, static fn (array $r): bool => is_string($r['url']) && str_starts_with($r['url'], '!'));

        foreach ($unclassed as $name => $r) {
            $failures[] = sprintf('%s %s: %s', $name, $r['path'], substr((string) $r['url'], 1));
        }

        foreach (array_diff_key($requests, $unclassed) as $key => $r) {
            foreach ([['stranger', $stranger], ['admin', $admin], ['reader', $reader]] as [$who, $person]) {
                if ('admin' === $who && ($r['admin'] || isset(self::ADMIN_MAY[$r['name']]))) {
                    continue;
                }

                $write = 'GET' !== $r['method'];

                if ('reader' === $who && (false === $write || isset(self::READER_MAY_WRITE[$r['name']]))) {
                    continue;
                }

                $status = $this->ask($person, $r['method'], (string) $r['url']);

                if ('stranger' === $who) {
                    $strangers[$key] = $status;
                }

                if (in_array($status, [403, 404], true) || isset(self::REFUSED_OTHERWISE[$r['name']])) {
                    continue;
                }

                $failures[] = sprintf('%-9s %3d  %-6s %s  (%s)', $who, $status, $r['method'], $r['url'], $key);
            }
        }

        // Before Alice's own requests below, which may well touch her rows.
        $changed = array_keys(array_diff_assoc($before, $this->fingerprints()));

        // The control: where the stranger got a 404, Alice must get something
        // else, or the 404 may be the fixture's (no such content) and not the
        // access check. A 403 needs no control: only a guard says it.
        $this->em->clear();
        $alice = $this->em->find(User::class, $this->things['alice']);
        $owner = [];

        foreach (array_diff_key($requests, $unclassed) as $key => $r) {
            if ('GET' !== $r['method'] || $r['admin'] || 404 !== ($strangers[$key] ?? null) || isset(self::OWNER_MAY_NOT_SEE[$r['name']])) {
                continue;
            }

            $status = $this->ask($alice, 'GET', (string) $r['url']);

            if (404 === $status) {
                $owner[] = sprintf('%3d  %s  (%s)', $status, $r['url'], $key);
            }
        }

        self::assertSame([], $owner, "Alice could not reach these of her own, so the sweep proves nothing for them:\n" . implode("\n", $owner));
        self::assertGreaterThan(150, count($requests), 'the sweep asks fewer routes than it should');

        self::assertSame([], $failures, "These answered somebody who may not reach Alice's things:\n" . implode("\n", $failures));
        self::assertSame([], $changed, 'Alice\'s rows changed, or went, after the sweep: ' . implode(', ', $changed));
    }

    /**
     * Lists, search, counts, sidebars, exports and suggestions filter by the
     * set of accounts a person may read, not through the voter, so they are
     * asked separately: nothing of Alice's may show on any of them for a
     * stranger or an administrator. A member is left out on purpose: her
     * mailbox's mail is in their search and sidebar (mail.md, "Shared
     * mailboxes").
     */
    public function testNoListShowsAlicesThingsToAnybodyElse(): void
    {
        $this->seedAlice();
        $stranger = $this->person('stranger', ['ROLE_USER']);
        $admin    = $this->person('admin', ['ROLE_USER', 'ROLE_ADMIN']);
        $alice    = $this->em->find(User::class, $this->things['alice']);
        $address  = (string) $this->em->find(Account::class, $this->things['account'])?->email;
        $failures = [];

        foreach (self::LISTS as $url) {
            foreach ([['stranger', $stranger], ['admin', $admin]] as [$who, $person]) {
                $this->ask($person, 'GET', $url);
                $body = (string) $this->client->getResponse()->getContent();

                foreach (['Alice only', $address] as $secret) {
                    if (str_contains($body, $secret)) {
                        $failures[] = sprintf('%-9s %s shows "%s"', $who, $url, $secret);
                    }
                }
            }
        }

        // The control: these do show them to Alice, so the absence above
        // means something.
        $missing = [];

        foreach (self::LISTS_ALICE_SEES as $url) {
            $this->ask($alice, 'GET', $url);

            if (false === str_contains((string) $this->client->getResponse()->getContent(), 'Alice only')) {
                $missing[] = $url;
            }
        }

        self::assertSame([], $failures, implode("\n", $failures));
        self::assertSame([], $missing, 'Alice does not see her own things here, so the check proves nothing: ' . implode(', ', $missing));
    }

    /**
     * One request per route, method and parameter choice, keyed for the
     * report. A url starting with '!' says why it can't be built.
     *
     * @return array<string, array{name: string, path: string, method: string, url: string, admin: bool}>
     */
    private function requests(): array
    {
        $out = [];

        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $vars = $route->compile()->getPathVariables();

            if ([] === $vars || str_starts_with($name, '_') || isset(self::NOT_ABOUT_ALICE[$name])) {
                continue;
            }

            foreach (self::OTHER_SIGN_IN as $prefix) {
                if (str_starts_with($route->getPath(), $prefix)) {
                    continue 2;
                }
            }

            $choices = $this->choices($name, $route, $vars);

            if (is_string($choices)) {
                $out[$name] = ['name' => $name, 'path' => $route->getPath(), 'method' => 'GET', 'url' => '!' . $choices, 'admin' => false];

                continue;
            }

            $admin   = str_starts_with($route->getPath(), '/admin');
            $methods = array_values(array_diff($route->getMethods() ?: ['GET'], ['HEAD']));

            foreach ($methods as $method) {
                foreach ($choices as $i => $params) {
                    $url = static::getContainer()->get('router')->generate($name, $params);
                    $out[$name . ' ' . $method . ($i > 0 ? ' #' . $i : '')] = ['name' => $name, 'path' => $route->getPath(), 'method' => $method, 'url' => $url, 'admin' => $admin];
                }
            }
        }

        return $out;
    }

    /**
     * The parameter sets to try, or why there are none.
     *
     * @param list<string> $vars
     *
     * @return list<array<string, int|string>>|string
     */
    private function choices(string $name, Route $route, array $vars): array|string
    {
        $types = $this->argumentTypes($route);
        $sets  = [[]];

        foreach ($vars as $var) {
            $values = [];
            $spec   = self::SCALARS[$name][$var] ?? null;

            if ('id' === $var && isset(self::SCALARS[$name]['type'])) {
                $values[] = 0; // filled below, from {type}
            } elseif (null !== $spec) {
                foreach ((array) $spec as $one) {
                    $values[] = str_starts_with($one, '=') ? substr($one, 1) : ($this->things[$one] ?? null);
                }
            } elseif (null !== ($types[$var] ?? null) && isset(self::BY_CLASS[$types[$var]])) {
                $values[] = $this->things[self::BY_CLASS[$types[$var]]] ?? null;
            } elseif (null !== $route->getDefault($var)) {
                $values[] = $route->getDefault($var);
            } elseif (null !== ($types[$var] ?? null) && enum_exists($types[$var]) && is_subclass_of($types[$var], \BackedEnum::class)) {
                $values[] = $types[$var]::cases()[0]->value;
            } elseif (str_starts_with($route->getPath(), '/admin')) {
                // The admin pages are the admin's; a stranger is refused at
                // the door whatever the id.
                $values[] = $this->things[self::BY_CLASS[$types[$var] ?? ''] ?? 'account'] ?? 1;
            }

            if ([] === $values || in_array(null, $values, true)) {
                return sprintf('say what {%s} names (%s)', $var, $types[$var] ?? 'no typed argument');
            }

            // An `id` that is a thread on one choice and a message on the
            // other: the status routes take {type}/{id}.
            $next = [];

            foreach ($sets as $set) {
                foreach ($values as $value) {
                    $next[] = [...$set, $var => $value];
                }
            }

            $sets = $next;
        }

        if (isset(self::SCALARS[$name]['type'])) {
            $sets = array_map(fn (array $s): array => [...$s, 'id' => $this->things['message' === $s['type'] ? 'message' : 'thread']], $sets);
        }

        return $sets;
    }

    /** @return array<string, string> route variable => the class of the argument it fills */
    private function argumentTypes(Route $route): array
    {
        $controller = $route->getDefault('_controller');

        if (false === is_string($controller)) {
            return [];
        }

        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        $vars             = $route->compile()->getPathVariables();
        $types            = [];
        $unnamed          = [];

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if (false === $type instanceof ReflectionNamedType || [] !== $parameter->getAttributes(CurrentUser::class)) {
                continue;
            }

            $types[$parameter->getName()] = $type->getName();

            if (str_starts_with($type->getName(), 'App\\Entity\\') && false === in_array($parameter->getName(), $vars, true)) {
                $unnamed[] = $type->getName();
            }
        }

        // An entity argument not named for a variable is the one {id} fills
        // (`/{id}/folders/{mailbox}` → `Account $account, Mailbox $mailbox`).
        if (in_array('id', $vars, true) && 1 === count($unnamed)) {
            $types['id'] = $unnamed[0];
        }

        return $types;
    }

    private function ask(User $person, string $method, string $url): int
    {
        $this->client->loginUser($person);
        $this->client->request($method, $url, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'text/html']);

        $status = $this->client->getResponse()->getStatusCode();
        $this->em->clear();

        return $status;
    }
}
