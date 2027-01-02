<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\DTO\Mail\StartMailbox;
use App\Domain\Enum\AppLocale;
use App\Domain\Enum\MessageList\AttachmentDisplay;
use App\Domain\Enum\MessageList\DateDisplay;
use App\Domain\Enum\MessageList\LabelDisplay;
use App\Domain\Enum\MessageList\RowLayout;
use App\Domain\Enum\MessageList\RowPreview;
use App\Domain\Enum\MessageList\RowReveal;
use App\Domain\Enum\MessageList\SenderDisplay;
use App\Domain\Enum\Theme\UnreadEmphasis;
use App\Domain\Enum\Ai\ReplyContext;
use App\Domain\Enum\Ai\TranslationLanguage;
use App\Entity\Embeddable\AiPreferences;
use App\Service\Ai\AiAssistant;
use App\Entity\Ai\AiFeature;
use App\Service\Ai\AiPermissions;
use App\Domain\Enum\Mail\CategorySource;
use App\Domain\Enum\Mail\SearchSortOrder;
use App\Domain\Enum\Mail\SwipeAction;
use App\Domain\Helper\TimezoneHelper;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;

/**
 * The rest of Settings for the apps (#1119): one per-user object whose
 * properties are the typed properties on User the web reads and writes, so the
 * two cannot disagree about what a value means.
 *
 * A value outside a property's range is refused by name rather than clamped:
 * User's own setters clamp, which is right for a form that cannot send
 * anything else, and wrong for an API whose caller would never learn its
 * value was changed.
 */
final class PreferencesMapper
{
    /**
     * The installation's switches, for what the assistant may be asked to do
     * at all (#1126). Optional so the mapper can be built bare, as the
     * Session builder's fallback does; without it no feature can be switched
     * on, which is the safe reading.
     */
    public function __construct(private readonly ?AiAssistant $ai = null)
    {
    }

    public const string SINGLETON_ID = 'singleton';

    public const array PROPERTIES = [
        'firstName', 'lastName', 'jobTitle', 'phone', 'timeZone', 'locale',
        'markReadAfter', 'archiveMarksRead', 'conversationView', 'newestFirst',
        'swipeLeft', 'swipeRight', 'deleteNowButtons', 'searchSort', 'accountInboxTabs',
        'labelsByAccount', 'labelsApart', 'foldersInLabels',
        'pinDurationDays', 'pinKeepOnMove', 'pinReminderAt',
        'notificationContent',
        'protectSubject', 'autocryptHeader', 'attachPublicKey', 'signPlainMail', 'blockPartialEncryption',
        'lookUpKeyServers',
        'publishLibravatar',
        'inboxTabs', 'tabSorting', 'tabSortingOverridesProvider',
        'assistantFeatures', 'assistantAboutMe', 'assistantInstructions',
        'assistantReplyContext', 'assistantTranslateInto',
        'messageList', 'forwardQuoteFolded', 'sendFeedback', 'undoSendSeconds', 'replyAllByDefault',
        'sendAndArchiveByDefault', 'startMailbox',
    ];

    /**
     * The message list card's choices (#1128), by key: an enum's values, or
     * true and false for a switch. MessageList::applyArray() ignores a value
     * outside them; here it is refused, so an app learns rather than guesses.
     */
    private const array LIST_ENUMS = [
        'layout'         => RowLayout::class,
        'preview'        => RowPreview::class,
        'attachments'    => AttachmentDisplay::class,
        'labels'         => LabelDisplay::class,
        'sender'         => SenderDisplay::class,
        'date'           => DateDisplay::class,
        'star'           => RowReveal::class,
        'unreadEmphasis' => UnreadEmphasis::class,
    ];

    private const array LIST_SWITCHES = ['messageCount', 'replied', 'avatars', 'accountCorner', 'tabUnreadCount'];

    private const array BOOLEANS = [
        'conversationView'       => 'conversationView',
        'newestFirst'            => 'conversationNewestFirst',
        'archiveMarksRead'       => 'archiveMarksRead',
        'deleteNowButtons'       => 'deleteNowButtons',
        'accountInboxTabs'       => 'accountInboxTabs',
        'labelsByAccount'        => 'labelsByAccount',
        'labelsApart'            => 'labelsApart',
        'foldersInLabels'        => 'foldersInLabels',
        'pinKeepOnMove'          => 'pinKeepOnMove',
        'notificationContent'    => 'notifyShowsContent',
        'protectSubject'         => 'protectSubject',
        'autocryptHeader'        => 'autocryptHeader',
        'attachPublicKey'        => 'attachPublicKey',
        'signPlainMail'          => 'signPlainMail',
        'blockPartialEncryption' => 'blockPartialEncryption',
        'lookUpKeyServers'       => 'lookUpKeyServers',
        'publishLibravatar'      => 'publishesLibravatar',
        // Reply all first where a mail offers both (#1139).
        'replyAllByDefault'      => 'replyAllByDefault',
        'sendAndArchiveByDefault' => 'sendAndArchiveByDefault',
    ];

    /**
     * @return array<string,mixed>
     */
    public function toJmap(User $user): array
    {
        $object = [
            'id'              => self::SINGLETON_ID,
            'firstName'       => $user->nameFirst ?? '',
            'lastName'        => $user->nameLast ?? '',
            'jobTitle'        => $user->jobTitle,
            'phone'           => $user->phone,
            'timeZone'        => $user->timezone,
            'locale'          => $user->locale,
            'markReadAfter'   => $user->markReadAfter,
            'swipeLeft'       => $user->swipeLeftAction->value,
            'swipeRight'      => $user->swipeRightAction->value,
            'searchSort'      => $user->searchSortOrder->value,
            // Where plMail opens (#1403), as StartMailbox writes it. The app
            // checks the place against its own lists and opens the Inbox when
            // it is gone, as StartMailboxResolver does for the web.
            'startMailbox'    => $user->startMailbox->value(),
            'pinDurationDays' => $user->pinDurationDays,
            'pinReminderAt'   => $user->pinReminderAt,
            // The sorting card (#1124): tabs at all, what files mail into
            // them, and whether that outranks the provider's own answer.
            'inboxTabs'                   => $user->categorySorting->tabs,
            'tabSorting'                  => CategorySource::from_($user->categorySorting->source)->value,
            'tabSortingOverridesProvider' => $user->categorySorting->overrideProvider,
            // Settings → Assistant (#1126): the person's own switch per
            // feature, and what they told the assistant.
            'assistantFeatures'      => $this->assistantFeatures($user),
            'assistantAboutMe'       => $user->aiPreferences->aboutMe,
            'assistantInstructions'  => $user->aiPreferences->systemPrompt,
            'assistantReplyContext'  => $user->aiPreferences->replyContext->value,
            'assistantTranslateInto' => $user->aiPreferences->translateInto,
            // Reading and writing (#1128): the list's look, and composing.
            'messageList'            => $user->messageList->toArray(),
            'forwardQuoteFolded'     => false !== $user->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, true),
            'sendFeedback'           => User::SEND_FEEDBACK_HOLD === $user->getSetting(User::SETTING_COMPOSE_SEND_FEEDBACK)
                ? User::SEND_FEEDBACK_HOLD
                : User::SEND_FEEDBACK_OPTIMISTIC,
            // How long a send is held for Undo (#1228), in seconds; 0 is Off.
            // An app hands it back as HOLDFOR, so its Undo lasts as long as
            // the web's.
            'undoSendSeconds'        => $user->undoSendSeconds,
        ];

        foreach (self::BOOLEANS as $property => $field) {
            $object[$property] = $user->{$field};
        }

        return $object;
    }

    public function state(User $user): string
    {
        return substr(hash('xxh128', json_encode($this->toJmap($user), JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * What the session advertises, so an app can bound its controls before
     * the first get answers.
     *
     * @return array<string,mixed>
     */
    public function capability(?User $user = null, ?AiPermissions $ai = null): array
    {
        return [
            'locales'            => AppLocale::values(),
            'swipeActions'       => array_map(static fn (SwipeAction $action): string => $action->value, SwipeAction::cases()),
            'searchSorts'        => array_map(static fn (SearchSortOrder $sort): string => $sort->value, SearchSortOrder::cases()),
            'markReadMaxSeconds' => User::MARK_READ_MAX_SECONDS,
            'pinDurationMaxDays' => User::PIN_DURATION_MAX_DAYS,
            'pinReminderMax'     => User::PIN_REMINDER_MAX,
            'tabSortings'        => array_map(static fn (CategorySource $source): string => $source->value, CategorySource::cases()),
            // Whether the assistant may be chosen to sort: the page offers it
            // greyed out otherwise, and says why.
            'tabSortingAssistant' => null !== $user && null !== $ai && $ai->allows($user, AiFeature::Categorise),
            // What the installation offers: a feature not listed cannot be
            // switched on, and the web shows "switched off by your
            // administrator" beside it.
            'assistantFeatures'        => array_values(array_map(
                static fn (AiFeature $feature): string => $feature->value,
                array_filter(AiFeature::cases(), fn (AiFeature $feature): bool => true === $this->ai?->isEnabledFor($feature)),
            )),
            'assistantReplyContexts'   => array_map(static fn (ReplyContext $context): string => $context->value, ReplyContext::cases()),
            'translationLanguages'     => array_map(static fn (TranslationLanguage $language): string => $language->value, TranslationLanguage::cases()),
            'assistantAboutMeMax'      => AiPreferences::MAX_ABOUT_ME,
            'assistantInstructionsMax' => AiPreferences::MAX_SYSTEM_PROMPT,
            'messageList'              => self::listChoices(),
            'sendFeedbacks'            => [User::SEND_FEEDBACK_OPTIMISTIC, User::SEND_FEEDBACK_HOLD],
            'undoSendChoices'          => User::UNDO_SEND_CHOICES,
        ];
    }

    /**
     * Checks a whole patch before anything is written, so a refused property
     * leaves the others untouched too.
     *
     * @param array<array-key,mixed> $patch
     *
     * @throws MethodException
     */
    public function validate(array $patch): void
    {
        foreach ($patch as $property => $value) {
            $property = (string) $property;

            if ('id' === $property && self::SINGLETON_ID === $value) {
                continue;
            }

            if (false === in_array($property, self::PROPERTIES, true)) {
                throw $this->refuse(sprintf('"%s" is not a Preferences property. Use one of: %s.', $property, implode(', ', self::PROPERTIES)));
            }

            $this->check($property, $value);
        }
    }

    /**
     * @param array<array-key,mixed> $patch already validated
     */
    public function apply(User $user, array $patch): void
    {
        foreach ($patch as $property => $value) {
            $property = (string) $property;

            if (true === array_key_exists($property, self::BOOLEANS)) {
                $user->{self::BOOLEANS[$property]} = $value;
                continue;
            }

            match ($property) {
                'firstName'       => $user->nameFirst = trim($value),
                'lastName'        => $user->nameLast = trim($value),
                'jobTitle'        => $user->jobTitle = $this->optional($value),
                'phone'           => $user->phone = $this->optional($value),
                'timeZone'        => $user->timezone = $value,
                'locale'          => $user->locale = $value,
                'markReadAfter'   => $user->markReadAfter = $value,
                'swipeLeft'       => $user->swipeLeftAction = SwipeAction::from($value),
                'swipeRight'      => $user->swipeRightAction = SwipeAction::from($value),
                'searchSort'      => $user->searchSortOrder = SearchSortOrder::from($value),
                'startMailbox'    => $user->startMailbox = StartMailbox::parse($value) ?? StartMailbox::inbox(),
                'pinDurationDays' => $user->pinDurationDays = $value,
                'pinReminderAt'   => $user->pinReminderAt = $value,
                'inboxTabs'       => $user->categorySorting->tabs = $value,
                'tabSorting'      => $user->categorySorting->source = CategorySource::from($value)->value,
                'tabSortingOverridesProvider' => $user->categorySorting->overrideProvider = $value,
                'assistantFeatures'      => $this->applyFeatures($user, $value),
                'assistantAboutMe'       => $user->aiPreferences->aboutMe = $value,
                'assistantInstructions'  => $user->aiPreferences->systemPrompt = $value,
                'assistantReplyContext'  => $user->aiPreferences->replyContext = ReplyContext::from($value),
                'assistantTranslateInto' => $user->aiPreferences->translateInto = $value,
                'messageList'            => $user->messageList->applyArray($value),
                // Stored as the page stores them: the default is no value.
                'forwardQuoteFolded'     => $user->setSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, true === $value ? null : false),
                'sendFeedback'           => $user->setSetting(User::SETTING_COMPOSE_SEND_FEEDBACK, User::SEND_FEEDBACK_HOLD === $value ? $value : null),
                'undoSendSeconds'        => $user->undoSendSeconds = $value,
                default           => null,
            };
        }
    }

    /**
     * @throws MethodException
     */
    private function check(string $property, mixed $value): void
    {
        if (true === array_key_exists($property, self::BOOLEANS)) {
            if (false === is_bool($value)) {
                throw $this->refuse(sprintf('"%s" must be true or false.', $property));
            }

            return;
        }

        $valid = match ($property) {
            'firstName', 'lastName' => is_string($value) && '' !== trim($value) && mb_strlen($value) <= 255,
            'jobTitle'              => null === $value || (is_string($value) && mb_strlen($value) <= 100),
            'phone'                 => null === $value || (is_string($value) && mb_strlen($value) <= 50),
            'timeZone'              => null === $value || (is_string($value) && TimezoneHelper::isKnown($value)),
            'locale'                => null === $value || (is_string($value) && null !== AppLocale::tryFrom($value)),
            'markReadAfter'         => null === $value || (is_int($value) && $value >= 0 && $value <= User::MARK_READ_MAX_SECONDS),
            'swipeLeft', 'swipeRight' => is_string($value) && null !== SwipeAction::tryFrom($value),
            'searchSort'            => is_string($value) && null !== SearchSortOrder::tryFrom($value),
            // Only the spelling: a place that has gone since is opened as the
            // Inbox, not refused — StartMailboxResolver.
            'startMailbox'          => is_string($value) && null !== StartMailbox::parse($value),
            'pinDurationDays'       => null === $value || (is_int($value) && $value >= 1 && $value <= User::PIN_DURATION_MAX_DAYS),
            'pinReminderAt'         => is_int($value) && $value >= 0 && $value <= User::PIN_REMINDER_MAX,
            'inboxTabs', 'tabSortingOverridesProvider' => is_bool($value),
            'tabSorting'            => is_string($value) && null !== CategorySource::tryFrom($value),
            'assistantFeatures'     => $this->validFeatures($value),
            'assistantAboutMe'      => is_string($value) && mb_strlen(trim($value)) <= AiPreferences::MAX_ABOUT_ME,
            'assistantInstructions' => is_string($value) && mb_strlen(trim($value)) <= AiPreferences::MAX_SYSTEM_PROMPT,
            'assistantReplyContext' => is_string($value) && null !== ReplyContext::tryFrom($value),
            'assistantTranslateInto' => null === $value || (is_string($value) && null !== TranslationLanguage::tryFrom($value)),
            'messageList'           => $this->validList($value),
            'forwardQuoteFolded'    => is_bool($value),
            'sendFeedback'          => in_array($value, [User::SEND_FEEDBACK_OPTIMISTIC, User::SEND_FEEDBACK_HOLD], true),
            // One of the offered choices, not any number of seconds: the
            // web's control could not show anything else.
            'undoSendSeconds'       => in_array($value, User::UNDO_SEND_CHOICES, true),
            default                 => false,
        };

        if (false === $valid) {
            throw $this->refuse(sprintf('"%s" has a value this server does not accept; see the preferences capability for the ranges.', $property));
        }
    }

    /**
     * Every feature with the person's own switch: true unless they switched
     * it off. Whether the installation offers it is the capability's.
     *
     * @return array<string, bool>
     */
    private function assistantFeatures(User $user): array
    {
        $features = [];

        foreach (AiFeature::cases() as $feature) {
            $features[$feature->value] = $user->aiPreferences->allows($feature);
        }

        return $features;
    }

    /**
     * Any subset of the features, each true or false; on only for one the
     * installation offers, as the page refuses it (409) otherwise.
     */
    private function validFeatures(mixed $value): bool
    {
        if (false === is_array($value) || ([] !== $value && true === array_is_list($value))) {
            return false;
        }

        foreach ($value as $key => $on) {
            $feature = AiFeature::tryFrom((string) $key);

            if (null === $feature || false === is_bool($on)) {
                return false;
            }

            if (true === $on && true !== $this->ai?->isEnabledFor($feature)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $value
     */
    private function applyFeatures(User $user, array $value): void
    {
        foreach ($value as $key => $on) {
            $user->aiPreferences->switch(AiFeature::from((string) $key), $on);
        }
    }

    /**
     * Each key's choices, the switches as [true, false].
     *
     * @return array<string, list<string|bool>>
     */
    private static function listChoices(): array
    {
        $choices = [];

        foreach (self::LIST_ENUMS as $key => $enum) {
            $choices[$key] = array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());
        }

        foreach (self::LIST_SWITCHES as $key) {
            $choices[$key] = [true, false];
        }

        return $choices;
    }

    /** Any subset of the card's keys, each one of its choices. */
    private function validList(mixed $value): bool
    {
        if (false === is_array($value) || ([] !== $value && true === array_is_list($value))) {
            return false;
        }

        foreach ($value as $key => $choice) {
            $key = (string) $key;

            $valid = match (true) {
                isset(self::LIST_ENUMS[$key])                      => is_string($choice) && null !== self::LIST_ENUMS[$key]::tryFrom($choice),
                in_array($key, self::LIST_SWITCHES, true)          => is_bool($choice),
                default                                            => false,
            };

            if (false === $valid) {
                return false;
            }
        }

        return true;
    }

    private function optional(?string $value): ?string
    {
        $value = null === $value ? null : trim($value);

        return '' === $value ? null : $value;
    }

    private function refuse(string $description): MethodException
    {
        return new MethodException('invalidProperties', $description);
    }
}
