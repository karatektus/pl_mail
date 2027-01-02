<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Domain\Enum\AppLocale;
use App\Domain\Enum\Mail\AutoAdvance;
use App\Domain\Enum\Mail\SenderPictureKind;
use App\Domain\Enum\Mail\SidebarRow;
use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\BackgroundPreset;
use App\Domain\Enum\Theme\Density;
use App\Domain\Enum\Theme\FontFamily;
use App\Domain\Enum\Theme\MotionLevel;
use App\Domain\Enum\Theme\Theme;
use App\Domain\Enum\User\ClockFormat;
use App\Domain\Enum\User\ClockPlacement;
use App\Entity\Embeddable\Appearance;
use App\Domain\Helper\TimezoneHelper;
use App\Entity\Ai\AiFeature;
use App\Entity\User\User;

/**
 * Every user setting the web's settings tree has, card by card (#1030).
 *
 * Labels and hints are the keys the web's own cards print, so a phone reads
 * what the browser reads. A card whose controls need a screen of their own —
 * an editor, a list, a sign-in flow — is a link: `screen` names it for an app
 * that has a native editor, and an app that does not opens the card on the
 * web. SettingsCatalogueTest fails for a card of SettingsNavigation that is
 * in neither form, so a card added to the web cannot be forgotten here.
 */
final class SettingsDefinitions
{
    /**
     * @return list<Setting>
     */
    public static function all(): array
    {
        return [
            // ── Account ───────────────────────────────────────────────
            self::text('firstName', 'card-profile', 'profile.field.name_first', 'pref:firstName', 255),
            self::text('lastName', 'card-profile', 'profile.field.name_last', 'pref:lastName', 255),
            self::text('jobTitle', 'card-profile', 'profile.field.job_title', 'pref:jobTitle', 100),
            self::text('phone', 'card-profile', 'profile.field.phone', 'pref:phone', 50),
            self::link('profilePicture', 'card-profile', 'profile.field.avatar', 'profilePicture'),
            self::bool('publishLibravatar', 'card-libravatar', 'settings.libravatar.publish', 'pref:publishLibravatar', 'settings.libravatar.publish_hint'),
            self::link('handwriting', 'card-handwriting', 'settings.handwriting.heading', 'handwriting'),
            self::link('password', 'card-password', 'settings.password.heading', 'password'),
            self::link('twoFactor', 'card-two-factor', 'settings.security.heading', 'twoFactor'),
            self::link('appPasswords', 'card-app-passwords', 'settings.app_passwords.heading', 'appPasswords'),
            self::link('appSetup', 'card-app-setup', 'settings.app_passwords.setup_heading', 'appSetup'),
            self::link('encryptionStatus', 'card-encryption-status', 'encryption.status.heading', 'encryptionKeys'),
            self::link('encryptionKeys', 'card-encryption-keys', 'encryption.keys.heading', 'encryptionKeys'),
            self::link('smime', 'card-smime', 'encryption.smime.heading', 'smime'),
            self::bool('lookUpKeyServers', 'card-contact-keys', 'contact_keys.key_servers.label', 'pref:lookUpKeyServers', 'contact_keys.key_servers.hint'),
            self::link('contactKeys', 'card-contact-keys', 'contact_keys.heading', 'contactKeys'),
            self::link('decryptedMail', 'card-decrypted-mail', 'encryption.decrypted.heading', 'decryptedMail'),
            self::bool('protectSubject', 'card-encrypted-sending', 'encryption.sending.protect_subject.label', 'pref:protectSubject', 'encryption.sending.protect_subject.hint'),
            self::bool('autocryptHeader', 'card-encrypted-sending', 'encryption.sending.autocrypt.label', 'pref:autocryptHeader', 'encryption.sending.autocrypt.hint'),
            self::bool('attachPublicKey', 'card-encrypted-sending', 'encryption.sending.attach_key.label', 'pref:attachPublicKey', 'encryption.sending.attach_key.hint'),
            self::bool('signPlainMail', 'card-encrypted-sending', 'encryption.sending.sign_plain.label', 'pref:signPlainMail', 'encryption.sending.sign_plain.hint'),
            self::bool('blockPartialEncryption', 'card-encrypted-sending', 'encryption.sending.block_partial.label', 'pref:blockPartialEncryption', 'encryption.sending.block_partial.hint'),
            self::link('wkd', 'card-wkd', 'encryption.wkd.heading', 'wkd'),

            // ── General ───────────────────────────────────────────────
            new Setting(
                id: 'locale', card: 'card-language', type: SettingType::Choice,
                labelKey: 'settings.language.heading', hintKey: 'settings.language.subheading', source: 'pref:locale',
                options: array_map(static fn (AppLocale $locale): SettingOption => new SettingOption($locale->value, literal: $locale->nativeLabel()), AppLocale::cases()),
                nullLabelKey: 'settings.catalogue.server_default',
            ),
            new Setting(
                id: 'timeZone', card: 'card-timezone', type: SettingType::Choice,
                labelKey: 'settings.timezone.label', source: 'pref:timeZone',
                options: array_map(static fn (string $zone): SettingOption => new SettingOption($zone, literal: $zone), TimezoneHelper::identifiers()),
                nullLabelKey: 'settings.timezone.follow_default',
            ),
            new Setting(
                id: 'clock', card: 'card-clock', type: SettingType::Choice,
                labelKey: 'settings.clock.label', source: 'user:clock',
                options: self::clockOptions(), nullLabelKey: 'settings.clock.follow_language',
            ),
            self::choice('clockPlacement', 'card-clock', 'settings.clock.placement.label', 'user:clockPlacement', array_values(array_map(
                static fn (ClockPlacement $placement): SettingOption => new SettingOption($placement->value, $placement->transKey()),
                array_filter(ClockPlacement::cases(), static fn (ClockPlacement $placement): bool => ClockPlacement::Sidebar !== $placement),
            ))),
            // Named as the theme picker names them: a theme with a mark of
            // its own by that mark's name.
            self::choice('theme', 'card-theme', 'settings.appearance.theme.heading', 'appearance:theme', array_map(
                static fn (Theme $theme): SettingOption => new SettingOption($theme->value, null !== $theme->logoStyle()
                    ? sprintf('settings.appearance.logo.style.%s', $theme->value)
                    : sprintf('settings.appearance.theme.%s', $theme->value)),
                Theme::cases(),
            )),
            self::choice('darkReading', 'card-dark-reading', 'settings.appearance.dark_reading.heading', 'appearance:darkReading', [
                new SettingOption(true, 'settings.appearance.dark_reading.follow'),
                new SettingOption(false, 'settings.appearance.dark_reading.light'),
            ], 'settings.appearance.dark_reading.hint'),
            new Setting(id: 'accent', card: 'card-accent', type: SettingType::Color, labelKey: 'settings.appearance.accent.heading', source: 'appearance:accent'),
            self::choice('backgroundKind', 'card-background', 'settings.appearance.background.heading', 'appearance:backgroundKind', [
                new SettingOption(BackgroundKind::Theme->value, 'settings.appearance.background.theme'),
                new SettingOption(BackgroundKind::Preset->value, 'settings.appearance.background.preset'),
                new SettingOption(BackgroundKind::Solid->value, 'settings.appearance.background.solid'),
                new SettingOption(BackgroundKind::Custom->value, 'settings.appearance.background.upload'),
            ]),
            new Setting(
                id: 'backgroundPreset', card: 'card-background', type: SettingType::Choice,
                labelKey: 'settings.appearance.background.preset', source: 'appearance:backgroundPreset',
                options: array_map(static fn (BackgroundPreset $preset): SettingOption => new SettingOption($preset->value, literal: ucfirst($preset->value)), BackgroundPreset::cases()),
                nullLabelKey: 'settings.appearance.background.theme',
            ),
            new Setting(
                id: 'backgroundSolid', card: 'card-background', type: SettingType::Color,
                labelKey: 'settings.appearance.background.solid', source: 'appearance:backgroundSolid',
                nullLabelKey: 'settings.appearance.background.theme',
            ),
            self::slider('paneAlpha', Appearance::RANGE_PANE_ALPHA, 0.01, true),
            self::slider('popoverAlpha', Appearance::RANGE_POPOVER_ALPHA, 0.01, true),
            self::slider('paneBlur', Appearance::RANGE_PANE_BLUR, 1, false),
            self::slider('radius', Appearance::RANGE_RADIUS, 0.125, false),
            self::slider('scrimAlpha', Appearance::RANGE_SCRIM_ALPHA, 0.05, false),
            self::enumChoice('density', 'card-density', 'settings.appearance.density.heading', Density::cases(), 'settings.appearance.density'),
            self::surfaceDensity('sidebar'),
            self::surfaceDensity('reading'),
            self::enumChoice('fontFamily', 'card-typography', 'settings.appearance.typography.family', FontFamily::cases(), 'settings.appearance.typography.font'),
            new Setting(
                id: 'fontScale', card: 'card-typography', type: SettingType::Number,
                labelKey: 'settings.appearance.typography.scale', source: 'appearance:fontScale',
                min: Appearance::RANGE_FONT_SCALE['min'], max: Appearance::RANGE_FONT_SCALE['max'], step: 0.025,
            ),
            self::enumChoice('motion', 'card-motion', 'settings.appearance.motion.heading', MotionLevel::cases(), 'settings.appearance.motion'),
            // The mark is painted: a grid of motifs, colours and an upload.
            self::link('logo', 'card-logo', 'settings.appearance.logo.heading', 'appearance'),
            // The web page's own stylesheet: an app has nothing to wear it on.
            self::link('customCss', 'card-custom-css', 'settings.custom_css.heading', null),
            self::bool('sidebarPeek', 'card-sidebar', 'settings.sidebar.peek.title', 'user:sidebarPeek', 'settings.sidebar.peek.hint'),
            self::bool('sidebarAccountDots', 'card-sidebar', 'settings.sidebar.account_dots.title', 'user:sidebarAccountDots', 'settings.sidebar.account_dots.hint'),
            ...self::sidebarMore(),
            self::choice('swipeRight', 'card-swipe-actions', 'settings.swipe_actions.right.label', 'pref:swipeRight', self::swipeOptions(), 'settings.swipe_actions.hint'),
            self::choice('swipeLeft', 'card-swipe-actions', 'settings.swipe_actions.left.label', 'pref:swipeLeft', self::swipeOptions()),
            self::link('shortcuts', 'card-shortcuts', 'settings.shortcuts.heading', null),
            self::link('browserNotifications', 'card-notifications', 'settings.notifications.heading', null),
            self::bool('notificationContent', 'card-notification-rules', 'settings.notifications.show_content', 'pref:notificationContent', 'settings.notifications.show_content_hint'),
            self::bool('notifySkipRead', 'card-notification-rules', 'settings.notifications.skip_read', 'user:notifySkipRead', 'settings.notifications.skip_read_hint'),
            // Which tabs and labels ring: a list of the person's own.
            self::link('notificationRules', 'card-notification-rules', 'settings.notifications.notify_for', 'notificationRules'),
            self::link('tabIcon', 'card-tab-icon', 'settings.notifications.tab_icon_heading', null),
            self::link('whatsNew', 'card-whats-new', 'settings.whats_new.heading', null),

            // ── Mail accounts ─────────────────────────────────────────
            self::link('accounts', 'card-accounts', 'settings.accounts.heading', 'accounts'),
            self::link('sharedMailboxes', 'card-shared-mailboxes', 'settings.shared_mailboxes.heading', 'sharedMailboxes'),
            self::link('aliases', 'card-aliases', 'settings.aliases.heading', 'aliases'),
            self::link('accountHealth', 'card-health', 'settings.health.heading', 'accountHealth'),

            // ── Inbox ─────────────────────────────────────────────────
            self::link('unifiedInboxes', 'card-unified-inboxes', 'settings.unified_inboxes.heading', 'unifiedInboxes'),
            // Where plMail opens (#1403): a place among the inboxes and the
            // label rows, which are the app's own lists to pick from, so a
            // screen of its own. The value is Preferences' `startMailbox`.
            self::link('startMailbox', 'card-start-mailbox', 'settings.start_mailbox.heading', 'startMailbox'),
            // A live preview of a row at three widths: nothing to set.
            self::link('listPreview', 'card-list-preview', 'settings.message_list.preview.heading', null),
            self::choice('conversationView', 'card-conversation-view', 'settings.conversation_view.label', 'pref:conversationView', [
                new SettingOption(true, 'settings.conversation_view.conversations'),
                new SettingOption(false, 'settings.conversation_view.emails'),
            ], 'settings.conversation_view.hint'),
            self::listChoice('layout', 'card-list-layout', 'settings.message_list.layout', ['wide', 'fit', 'stacked']),
            self::surfaceDensity('list', 'card-list-layout', 'settings.message_list.density.label'),
            self::listChoice('preview', 'card-list-layout', 'settings.message_list.preview_lines', ['none', 'inline', 'one', 'two']),
            self::listChoice('attachments', 'card-list-content', 'settings.message_list.attachments', ['hidden' => 'settings.message_list.hidden', 'icon', 'chips']),
            self::listChoice('labels', 'card-list-content', 'settings.message_list.labels', ['hidden' => 'settings.message_list.hidden', 'inline', 'line', 'dots']),
            self::listChoice('sender', 'card-list-content', 'settings.message_list.sender', ['everyone', 'latest']),
            self::listChoice('date', 'card-list-content', 'settings.message_list.date', ['smart', 'full']),
            self::listSwitch('messageCount', 'card-list-content', 'settings.message_list.count'),
            self::listSwitch('replied', 'card-list-content', 'settings.message_list.replied'),
            self::listChoice('star', 'card-list-markers', 'settings.message_list.star', ['hover' => 'settings.message_list.on_hover', 'always' => 'settings.message_list.always']),
            self::listSwitch('avatars', 'card-list-markers', 'settings.message_list.avatars'),
            self::listSwitch('accountCorner', 'card-list-markers', 'settings.message_list.corner'),
            self::listChoice('unreadEmphasis', 'card-list-markers', 'settings.message_list.unread', ['subtle', 'standard', 'strong']),
            new Setting(
                id: 'pinDurationDays', card: 'card-pinning', type: SettingType::Number,
                labelKey: 'settings.pinning.duration.label', hintKey: 'settings.pinning.duration.hint', source: 'pref:pinDurationDays',
                min: 1, max: User::PIN_DURATION_MAX_DAYS, step: 1, unitKey: 'settings.pinning.duration.custom_days',
                nullLabelKey: 'settings.pinning.duration.forever',
            ),
            new Setting(
                id: 'pinReminderAt', card: 'card-pinning', type: SettingType::Number,
                labelKey: 'settings.pinning.reminder.label', hintKey: 'settings.pinning.reminder.hint', source: 'pref:pinReminderAt',
                min: 0, max: User::PIN_REMINDER_MAX, step: 1,
            ),
            self::bool('pinKeepOnMove', 'card-pinning', 'settings.pinning.keep_on_move.label', 'pref:pinKeepOnMove', 'settings.pinning.keep_on_move.hint'),
            self::bool('inboxTabs', 'card-sorting', 'settings.sorting.tabs.label', 'pref:inboxTabs', 'settings.sorting.tabs.hint'),
            self::choice('tabSorting', 'card-sorting', 'settings.sorting.source.label', 'pref:tabSorting', [
                new SettingOption('rules', 'settings.sorting.source.rules'),
                new SettingOption('assistant', 'settings.sorting.source.assistant'),
            ]),
            self::choice('tabSortingOverridesProvider', 'card-sorting', 'settings.sorting.override.label', 'pref:tabSortingOverridesProvider', [
                new SettingOption(false, 'settings.sorting.override.provider'),
                new SettingOption(true, 'settings.sorting.override.plmail'),
            ], 'settings.sorting.override.hint'),
            self::bool('accountInboxTabs', 'card-sorting', 'settings.sorting.account_tabs.label', 'pref:accountInboxTabs', 'settings.sorting.account_tabs.hint'),
            self::link('inboxTabList', 'card-inbox-tabs', 'settings.categories.heading', 'inboxTabs'),
            self::bool('tabUnreadCount', 'card-tab-counts', 'settings.message_list.tab_counts.label', 'pref:messageList.tabUnreadCount', 'settings.message_list.tab_counts.hint'),
            self::bool('labelsByAccount', 'card-label-view', 'settings.labels.by_account.title', 'pref:labelsByAccount', 'settings.labels.by_account.hint'),
            self::bool('labelsApart', 'card-label-view', 'settings.labels.listing.apart', 'pref:labelsApart', 'settings.labels.listing.apart_hint'),
            self::bool('foldersInLabels', 'card-label-view', 'settings.labels.folders_in_labels.title', 'pref:foldersInLabels', 'settings.labels.folders_in_labels.hint'),
            self::link('labelList', 'card-labels', 'settings.labels.heading', 'labels'),
            self::link('filters', 'card-filters', 'settings.filters.heading', 'filters'),
            self::bool('deleteNowButtons', 'card-disposal', 'settings.disposal.delete_now', 'pref:deleteNowButtons', 'settings.disposal.delete_now_hint'),

            // ── Search ────────────────────────────────────────────────
            // Workspaces are the web's; the order results come in is everybody's.
            self::link('searchScope', 'card-search-scope', 'settings.search_scope.label', null),
            self::choice('searchSort', 'card-search-scope', 'search.sort.label', 'pref:searchSort', [
                new SettingOption('recent', 'search.sort.recent'),
                new SettingOption('relevance', 'search.sort.relevance'),
            ]),
            self::feature(AiFeature::Search, 'card-search-meaning'),

            // ── Reading & writing ─────────────────────────────────────
            // What follows a conversation that leaves the list (#856). An app
            // that reads conversations one at a time can follow it too.
            self::choice('autoAdvance', 'card-auto-advance', 'settings.auto_advance.label', 'user:autoAdvance', array_map(
                static fn (AutoAdvance $choice): SettingOption => new SettingOption($choice->value, sprintf('settings.auto_advance.%s', $choice->value)),
                AutoAdvance::cases(),
            ), 'settings.auto_advance.hint'),
            // Sending reactions (#1151): off hides the button in every client.
            self::bool('sendReactions', 'card-reactions', 'settings.reactions.label', 'user:sendReactions', 'settings.reactions.hint'),
            self::bool('alwaysShowImages', 'card-images', 'settings.images.always_show', 'user:alwaysShowImages', 'settings.images.always_show_hint'),
            // The senders whose images always load: a list to add to and prune.
            self::link('remoteImages', 'card-images', 'settings.images.senders.heading', 'remoteImages'),
            // The senders left as sent on a dark reading pane (#1181): the web's only.
            self::link('shownAsSent', 'card-as-sent', 'settings.as_sent.heading', null),
            ...array_map(static fn (SenderPictureKind $kind): Setting => self::bool(
                sprintf('senderPicture.%s', $kind->value), 'card-sender-pictures',
                sprintf('settings.sender_pictures.%s', $kind->value), sprintf('user:senderPicture.%s', $kind->value),
                sprintf('settings.sender_pictures.%s_hint', $kind->value),
            ), SenderPictureKind::lookups()),
            new Setting(
                id: 'markReadAfter', card: 'card-mark-read', type: SettingType::Number,
                labelKey: 'settings.mark_read.label', hintKey: 'settings.mark_read.seconds_hint', source: 'pref:markReadAfter',
                min: 0, max: User::MARK_READ_MAX_SECONDS, step: 1, unitKey: 'settings.mark_read.seconds',
                nullLabelKey: 'settings.mark_read.never',
            ),
            self::choice('archiveMarksRead', 'card-mark-read', 'settings.mark_read.archive', 'pref:archiveMarksRead', [
                new SettingOption(false, 'settings.mark_read.archive_keep'),
                new SettingOption(true, 'settings.mark_read.archive_read'),
            ], 'settings.mark_read.archive_hint'),
            self::choice('newestFirst', 'card-conversation-order', 'settings.conversation_order.label', 'pref:newestFirst', [
                new SettingOption(false, 'settings.conversation_order.oldest'),
                new SettingOption(true, 'settings.conversation_order.newest'),
            ], 'settings.conversation_order.hint'),
            self::choice('forwardQuoteFolded', 'card-compose-behaviour', 'settings.compose_behavior.forward_quote', 'pref:forwardQuoteFolded', [
                new SettingOption(true, 'settings.compose_behavior.folded'),
                new SettingOption(false, 'settings.compose_behavior.open'),
            ], 'settings.compose_behavior.forward_quote_hint'),
            self::choice('sendFeedback', 'card-compose-behaviour', 'settings.compose_behavior.send_feedback', 'pref:sendFeedback', [
                new SettingOption(User::SEND_FEEDBACK_OPTIMISTIC, 'settings.compose_behavior.send_optimistic'),
                new SettingOption(User::SEND_FEEDBACK_HOLD, 'settings.compose_behavior.send_hold'),
            ], 'settings.compose_behavior.send_feedback_hint'),
            // How long a send can be called off (#1228); 0 is Off.
            self::choice('undoSendSeconds', 'card-compose-behaviour', 'settings.compose_behavior.undo_send', 'pref:undoSendSeconds', array_map(
                static fn (int $seconds): SettingOption => 0 === $seconds
                    ? new SettingOption($seconds, 'settings.compose_behavior.undo_send_off')
                    : new SettingOption($seconds, 'settings.compose_behavior.undo_send_seconds', parameters: ['%seconds%' => $seconds]),
                User::UNDO_SEND_CHOICES,
            ), 'settings.compose_behavior.undo_send_hint'),
            self::choice('replyAllByDefault', 'card-compose-behaviour', 'settings.compose_behavior.default_reply', 'pref:replyAllByDefault', [
                new SettingOption(false, 'settings.compose_behavior.reply'),
                new SettingOption(true, 'settings.compose_behavior.reply_all'),
            ], 'settings.compose_behavior.default_reply_hint'),
            self::choice('sendAndArchiveByDefault', 'card-compose-behaviour', 'settings.compose_behavior.send_and_archive', 'pref:sendAndArchiveByDefault', [
                new SettingOption(false, 'compose.send'),
                new SettingOption(true, 'compose.send_and_archive'),
            ], 'settings.compose_behavior.send_and_archive_hint'),
            self::link('composeDefaults', 'card-read-receipts', 'settings.compose_defaults.heading', 'composeDefaults'),
            self::link('signature', 'card-signature', 'settings.signature.heading', 'signature'),
            self::link('templates', 'card-templates', 'settings.templates.heading', 'templates'),

            // ── Calendar & contacts ───────────────────────────────────
            self::link('calendars', 'card-calendars', 'settings.calendars.heading', 'calendars'),
            self::link('sharing', 'card-sharing', 'settings.sharing.heading', 'sharing'),
            self::link('contacts', 'card-contacts', 'settings.contacts.heading', 'contacts'),

            // ── Assistant ─────────────────────────────────────────────
            self::feature(AiFeature::WritingHelp, 'card-ai-features'),
            self::feature(AiFeature::Summary, 'card-ai-features'),
            self::feature(AiFeature::Translation, 'card-ai-features'),
            self::feature(AiFeature::Categorise, 'card-ai-features'),
            self::feature(AiFeature::ContactHelp, 'card-ai-features'),
            new Setting(
                id: 'assistantAboutMe', card: 'card-ai-notes', type: SettingType::Text,
                labelKey: 'settings.ai.notes.about_me_label', hintKey: 'settings.ai.notes.about_me_hint', source: 'pref:assistantAboutMe',
                maxLength: \App\Entity\Embeddable\AiPreferences::MAX_ABOUT_ME, multiline: true,
            ),
            new Setting(
                id: 'assistantInstructions', card: 'card-ai-notes', type: SettingType::Text,
                labelKey: 'settings.ai.notes.system_prompt_label', hintKey: 'settings.ai.notes.system_prompt_hint', source: 'pref:assistantInstructions',
                maxLength: \App\Entity\Embeddable\AiPreferences::MAX_SYSTEM_PROMPT, multiline: true,
            ),
            self::choice('assistantReplyContext', 'card-ai-context', 'settings.ai.context.heading', 'pref:assistantReplyContext', [
                new SettingOption('none', 'settings.ai.context.none', hintKey: 'settings.ai.context.none_hint'),
                new SettingOption('message', 'settings.ai.context.message', hintKey: 'settings.ai.context.message_hint'),
                new SettingOption('thread', 'settings.ai.context.thread', hintKey: 'settings.ai.context.thread_hint'),
            ]),
            new Setting(
                id: 'assistantTranslateInto', card: 'card-ai-context', type: SettingType::Choice,
                labelKey: 'settings.ai.translate_into.label', source: 'pref:assistantTranslateInto',
                options: self::translationOptions(),
                nullLabelKey: 'settings.ai.translate_into.follow_language',
            ),
            self::link('insights', 'card-insights', 'settings.insights.heading', null),

            // ── Integrations ──────────────────────────────────────────
            self::link('integrations', 'card-integrations', 'settings.integrations.heading', 'integrations'),
        ];
    }

    /**
     * A choice over an Appearance enum, each case labelled "<prefix>.<value>".
     *
     * @param list<\BackedEnum> $cases
     */
    private static function enumChoice(string $id, string $card, string $label, array $cases, string $prefix): Setting
    {
        return self::choice($id, $card, $label, sprintf('appearance:%s', $id), array_map(
            static fn (\BackedEnum $case): SettingOption => new SettingOption($case->value, sprintf('%s.%s', $prefix, $case->value)),
            $cases,
        ));
    }

    /**
     * One slider of the glass card, with the range Appearance clamps to.
     *
     * @param array{min: int|float, max: int|float} $range
     */
    private static function slider(string $field, array $range, int|float $step, bool $hinted): Setting
    {
        return new Setting(
            id: $field, card: 'card-glass', type: SettingType::Number,
            labelKey: sprintf('settings.appearance.glass.%s', $field),
            hintKey: $hinted ? sprintf('settings.appearance.glass.%sHint', $field) : null,
            source: sprintf('appearance:%s', $field),
            min: $range['min'], max: $range['max'], step: $step,
        );
    }

    /** One surface's density, or null to follow the density above. */
    private static function surfaceDensity(string $surface, string $card = 'card-density', ?string $labelKey = null): Setting
    {
        return new Setting(
            id: sprintf('%sDensity', $surface), card: $card, type: SettingType::Choice,
            labelKey: $labelKey ?? sprintf('settings.appearance.density.surface.%s', $surface), source: sprintf('appearance:%sDensity', $surface),
            options: array_map(static fn (Density $density): SettingOption => new SettingOption($density->value, sprintf('settings.appearance.density.%s', $density->value)), Density::cases()),
            nullLabelKey: 'settings.appearance.density.follow',
        );
    }

    /**
     * One switch per row the sidebar can put behind More; Inbox is pinned.
     *
     * @return list<Setting>
     */
    private static function sidebarMore(): array
    {
        $rows = array_filter(SidebarRow::cases(), static fn (SidebarRow $row): bool => false === $row->isPinned());

        return array_values(array_map(static fn (SidebarRow $row): Setting => new Setting(
            id: sprintf('sidebarMore.%s', $row->value), card: 'card-sidebar', type: SettingType::Boolean,
            labelKey: sprintf('sidebar.nav.%s', $row->value), hintKey: 'settings.sidebar.label',
            source: sprintf('user:sidebarMore.%s', $row->value),
        ), $rows));
    }

    /**
     * The formats, each with a sample time as the page shows one. A fixed
     * time rather than the current one, so the catalogue's text does not
     * change by the minute.
     *
     * @return list<SettingOption>
     */
    private static function clockOptions(): array
    {
        return array_map(
            static fn (ClockFormat $format): SettingOption => new SettingOption($format->value, sprintf('settings.clock.option.%s', $format->value), parameters: ['%sample%' => self::clockSample($format)]),
            ClockFormat::cases(),
        );
    }

    /** 14:30 in a format: the sample beside each choice of clock. */
    public static function clockSample(ClockFormat $format): string
    {
        return (new \DateTimeImmutable('2000-01-01 14:30'))->format($format->time());
    }

    private static function bool(string $id, string $card, string $label, string $source, ?string $hint = null): Setting
    {
        return new Setting(id: $id, card: $card, type: SettingType::Boolean, labelKey: $label, hintKey: $hint, source: $source);
    }

    private static function text(string $id, string $card, string $label, string $source, int $maxLength): Setting
    {
        return new Setting(id: $id, card: $card, type: SettingType::Text, labelKey: $label, source: $source, maxLength: $maxLength);
    }

    /**
     * @param list<SettingOption> $options
     */
    private static function choice(string $id, string $card, string $label, string $source, array $options, ?string $hint = null): Setting
    {
        return new Setting(id: $id, card: $card, type: SettingType::Choice, labelKey: $label, hintKey: $hint, source: $source, options: $options);
    }

    private static function link(string $id, string $card, string $label, ?string $screen): Setting
    {
        return new Setting(id: $id, card: $card, type: SettingType::Link, labelKey: $label, screen: $screen);
    }

    /**
     * A choice of the message list card: each value's label is
     * "<key>.<value>" unless the list maps it to a key of its own.
     *
     * @param array<int|string, string> $values
     */
    private static function listChoice(string $key, string $card, string $labelKey, array $values): Setting
    {
        $options = [];

        foreach ($values as $value => $label) {
            [$value, $label] = is_int($value) ? [$label, sprintf('%s.%s', $labelKey, $label)] : [$value, $label];
            $options[] = new SettingOption($value, $label);
        }

        $hint = sprintf('%s.hint', $labelKey);

        return new Setting(
            id: sprintf('messageList.%s', $key), card: $card, type: SettingType::Choice,
            labelKey: self::labelOf($labelKey), hintKey: $hint,
            source: sprintf('pref:messageList.%s', $key), options: $options,
        );
    }

    /** A shown/hidden switch of the message list card. */
    private static function listSwitch(string $key, string $card, string $labelKey): Setting
    {
        return new Setting(
            id: sprintf('messageList.%s', $key), card: $card, type: SettingType::Choice,
            labelKey: self::labelOf($labelKey), hintKey: sprintf('%s.hint', $labelKey),
            source: sprintf('pref:messageList.%s', $key),
            options: [new SettingOption(true, 'settings.message_list.shown'), new SettingOption(false, 'settings.message_list.hidden')],
        );
    }

    /** The list card's controls are labelled "<key>.label", hinted "<key>.hint". */
    private static function labelOf(string $key): string
    {
        return sprintf('%s.label', $key);
    }

    private static function feature(AiFeature $feature, string $card): Setting
    {
        return new Setting(
            id: sprintf('assistantFeatures.%s', $feature->value), card: $card, type: SettingType::Boolean,
            labelKey: sprintf('settings.ai.feature.%s', $feature->value),
            hintKey: sprintf('settings.ai.feature.%s_hint', $feature->value),
            source: sprintf('pref:assistantFeatures.%s', $feature->value),
        );
    }

    /**
     * @return list<SettingOption>
     */
    private static function swipeOptions(): array
    {
        return array_map(
            static fn (\App\Domain\Enum\Mail\SwipeAction $action): SettingOption => new SettingOption($action->value, sprintf('settings.swipe_actions.option.%s', $action->value)),
            \App\Domain\Enum\Mail\SwipeAction::cases(),
        );
    }

    /**
     * @return list<SettingOption>
     */
    private static function translationOptions(): array
    {
        return array_map(
            static fn (\App\Domain\Enum\Ai\TranslationLanguage $language): SettingOption => new SettingOption($language->value, localized: static fn (string $locale): string => $language->label($locale)),
            \App\Domain\Enum\Ai\TranslationLanguage::cases(),
        );
    }
}
