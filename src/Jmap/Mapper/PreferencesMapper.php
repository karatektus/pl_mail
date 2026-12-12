<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\Enum\AppLocale;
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
    public const string SINGLETON_ID = 'singleton';

    public const array PROPERTIES = [
        'firstName', 'lastName', 'jobTitle', 'phone', 'timeZone', 'locale',
        'markReadAfter', 'conversationView', 'newestFirst',
        'swipeLeft', 'swipeRight', 'deleteNowButtons', 'searchSort', 'accountInboxTabs',
        'labelsByAccount', 'foldersInLabels',
        'pinDurationDays', 'pinKeepOnMove', 'pinReminderAt',
        'notificationContent',
        'protectSubject', 'autocryptHeader', 'attachPublicKey', 'signPlainMail', 'blockPartialEncryption',
        'lookUpKeyServers',
        'publishLibravatar',
        'inboxTabs', 'tabSorting', 'tabSortingOverridesProvider',
    ];

    private const array BOOLEANS = [
        'conversationView'       => 'conversationView',
        'newestFirst'            => 'conversationNewestFirst',
        'deleteNowButtons'       => 'deleteNowButtons',
        'accountInboxTabs'       => 'accountInboxTabs',
        'labelsByAccount'        => 'labelsByAccount',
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
            'pinDurationDays' => $user->pinDurationDays,
            'pinReminderAt'   => $user->pinReminderAt,
            // The sorting card (#1124): tabs at all, what files mail into
            // them, and whether that outranks the provider's own answer.
            'inboxTabs'                   => $user->categorySorting->tabs,
            'tabSorting'                  => CategorySource::from_($user->categorySorting->source)->value,
            'tabSortingOverridesProvider' => $user->categorySorting->overrideProvider,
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
                'pinDurationDays' => $user->pinDurationDays = $value,
                'pinReminderAt'   => $user->pinReminderAt = $value,
                'inboxTabs'       => $user->categorySorting->tabs = $value,
                'tabSorting'      => $user->categorySorting->source = CategorySource::from($value)->value,
                'tabSortingOverridesProvider' => $user->categorySorting->overrideProvider = $value,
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
            'pinDurationDays'       => null === $value || (is_int($value) && $value >= 1 && $value <= User::PIN_DURATION_MAX_DAYS),
            'pinReminderAt'         => is_int($value) && $value >= 0 && $value <= User::PIN_REMINDER_MAX,
            'inboxTabs', 'tabSortingOverridesProvider' => is_bool($value),
            'tabSorting'            => is_string($value) && null !== CategorySource::tryFrom($value),
            default                 => false,
        };

        if (false === $valid) {
            throw $this->refuse(sprintf('"%s" has a value this server does not accept; see the preferences capability for the ranges.', $property));
        }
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
