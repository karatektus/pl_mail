<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Domain\Enum\AppLocale;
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
            self::link('clock', 'card-clock', 'settings.clock.heading', 'clock'),
            self::link('theme', 'card-theme', 'settings.appearance.theme.heading', 'appearance'),
            self::link('darkReading', 'card-dark-reading', 'settings.appearance.dark_reading.heading', 'appearance'),
            self::link('accent', 'card-accent', 'settings.appearance.accent.heading', 'appearance'),
            self::link('background', 'card-background', 'settings.appearance.background.heading', 'appearance'),
            self::link('glass', 'card-glass', 'settings.appearance.glass.heading', 'appearance'),
            self::link('density', 'card-density', 'settings.appearance.density.heading', 'appearance'),
            self::link('typography', 'card-typography', 'settings.appearance.typography.heading', 'appearance'),
            self::link('motion', 'card-motion', 'settings.appearance.motion.heading', 'appearance'),
            self::link('logo', 'card-logo', 'settings.appearance.logo.heading', 'appearance'),
            self::link('sidebar', 'card-sidebar', 'settings.sidebar.heading', null),
            self::choice('swipeRight', 'card-swipe-actions', 'settings.swipe_actions.right.label', 'pref:swipeRight', self::swipeOptions(), 'settings.swipe_actions.hint'),
            self::choice('swipeLeft', 'card-swipe-actions', 'settings.swipe_actions.left.label', 'pref:swipeLeft', self::swipeOptions()),
            self::link('shortcuts', 'card-shortcuts', 'settings.shortcuts.heading', null),
            self::link('browserNotifications', 'card-notifications', 'settings.notifications.heading', null),
            self::bool('notificationContent', 'card-notification-rules', 'settings.notifications.show_content', 'pref:notificationContent', 'settings.notifications.show_content_hint'),
            self::link('notificationRules', 'card-notification-rules', 'settings.notifications.rules_heading', 'notificationRules'),
            self::link('tabIcon', 'card-tab-icon', 'settings.notifications.tab_icon_heading', null),
            self::link('whatsNew', 'card-whats-new', 'settings.whats_new.heading', null),

            // ── Mail accounts ─────────────────────────────────────────
            self::link('accounts', 'card-accounts', 'settings.accounts.heading', 'accounts'),
            self::link('sharedMailboxes', 'card-shared-mailboxes', 'settings.shared_mailboxes.heading', 'sharedMailboxes'),
            self::link('aliases', 'card-aliases', 'settings.aliases.heading', 'aliases'),
            self::link('accountHealth', 'card-health', 'settings.health.heading', 'accountHealth'),

            // ── Inbox ─────────────────────────────────────────────────
            self::link('unifiedInboxes', 'card-unified-inboxes', 'settings.unified_inboxes.heading', 'unifiedInboxes'),
            // A live preview of a row at three widths: nothing to set.
            self::link('listPreview', 'card-list-preview', 'settings.message_list.preview.heading', null),
            self::choice('conversationView', 'card-conversation-view', 'settings.conversation_view.label', 'pref:conversationView', [
                new SettingOption(true, 'settings.conversation_view.conversations'),
                new SettingOption(false, 'settings.conversation_view.emails'),
            ], 'settings.conversation_view.hint'),
            self::listChoice('layout', 'card-list-layout', 'settings.message_list.layout', ['wide', 'fit', 'stacked']),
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
            self::link('remoteImages', 'card-images', 'settings.images.heading', 'remoteImages'),
            self::link('senderPictures', 'card-sender-pictures', 'settings.sender_pictures.heading', 'senderPictures'),
            new Setting(
                id: 'markReadAfter', card: 'card-mark-read', type: SettingType::Number,
                labelKey: 'settings.mark_read.label', hintKey: 'settings.mark_read.seconds_hint', source: 'pref:markReadAfter',
                min: 0, max: User::MARK_READ_MAX_SECONDS, step: 1, unitKey: 'settings.mark_read.seconds',
                nullLabelKey: 'settings.mark_read.never',
            ),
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
