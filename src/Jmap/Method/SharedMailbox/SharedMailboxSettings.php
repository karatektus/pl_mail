<?php

declare(strict_types=1);

namespace App\Jmap\Method\SharedMailbox;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;
use App\Service\Mail\SendPermission;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\SignatureProvider;
use App\Service\Mail\UnifiedInboxes;
use App\Twig\SenderAvatarExtension;

/**
 * A member's own settings for the mailboxes shared with them (#1078), as
 * SharedMailbox/get shows them and SharedMailbox/set changes them: the same
 * row and the same rules as Settings → Accounts → Shared with you
 * (SharedMailboxController). Nothing here changes the mailbox itself.
 */
final readonly class SharedMailboxSettings
{
    public const array PROPERTIES = [
        'id', 'name', 'nickname', 'colorIndex', 'customColor', 'hidden', 'alwaysVisible',
        'sortOrder', 'unifiedInboxId', 'showLabels', 'sendMode', 'senderName', 'signature',
    ];

    public const array SETTABLE = ['nickname', 'colorIndex', 'customColor', 'hidden', 'sortOrder', 'unifiedInboxId', 'showLabels', 'senderName', 'signature'];

    /** Matches the column (SharedMailboxPreference::$senderName). */
    private const int SENDER_NAME_MAX_LENGTH = 100;

    public function __construct(
        private SharedMailboxPreferences $preferences,
        private UnifiedInboxes           $inboxes,
        private SendPermission           $sending,
        private SignatureProvider        $signatures,
    ) {
    }

    /**
     * Every mailbox shared with the person, in their order.
     *
     * @return list<array<string, mixed>>
     */
    public function objects(User $user): array
    {
        $objects = [];

        foreach ($this->preferences->listed($user) as $position => $entry) {
            $objects[] = $this->object($user, $entry['account'], $entry['preference'], $entry['rights'], $position);
        }

        return $objects;
    }

    /** @param list<array<string, mixed>> $objects */
    public function state(array $objects): string
    {
        return substr(hash('xxh128', (string) json_encode($objects)), 0, 16);
    }

    /**
     * Applies one patch. Positions are collected rather than written, so
     * several moves in one call are arranged once (arrange()).
     *
     * @param array<string, mixed> $patch
     * @param array<int, int>      $positions account id => wanted position, filled here
     */
    public function apply(User $user, string $id, array $patch, array &$positions): void
    {
        $entry = $this->entry($user, $id);

        if (null === $entry) {
            throw new MethodException('notFound', 'No mailbox of that id is shared with you.');
        }

        $unknown = array_values(array_diff(array_map('strval', array_keys($patch)), self::SETTABLE));

        if ([] !== $unknown) {
            throw new MethodException('invalidProperties', sprintf('Not settable: %s.', implode(', ', $unknown)));
        }

        /** @var SharedMailboxPreference $preference */
        $preference = $entry['preference'];
        $account    = $entry['account'];

        if (array_key_exists('nickname', $patch)) {
            $nickname = trim(is_string($patch['nickname']) ? $patch['nickname'] : '');

            if (mb_strlen($nickname) > Account::NICKNAME_MAX_LENGTH) {
                throw new MethodException('invalidProperties', sprintf('A nickname is at most %d characters.', Account::NICKNAME_MAX_LENGTH));
            }

            $preference->nickname = '' === $nickname ? null : $nickname;
        }

        $this->applyColour($preference, $patch);

        if (array_key_exists('hidden', $patch)) {
            $hide = true === $patch['hidden'];

            if ($hide && true === $entry['rights']->alwaysVisible) {
                throw new MethodException('invalidProperties', 'This mailbox is always visible.');
            }

            $preference->hidden = $hide;

            // Out of the inbox too, as on the web.
            if ($hide) {
                $preference->inbox = null;
            }
        }

        if (array_key_exists('unifiedInboxId', $patch)) {
            $inboxId = $patch['unifiedInboxId'];

            if (null === $inboxId) {
                $preference->inbox = null;
            } else {
                $inbox = is_string($inboxId) && ctype_digit($inboxId) ? $this->inboxes->find($user, (int) $inboxId) : null;

                if (null === $inbox) {
                    throw new MethodException('invalidProperties', 'That is not one of your unified inboxes.');
                }

                if (true === $preference->hidden && false === $entry['rights']->alwaysVisible) {
                    throw new MethodException('invalidProperties', 'A hidden mailbox is in no inbox.');
                }

                $preference->inbox = $inbox;
            }
        }

        // Its labels in the merged label list while its mail is in an inbox
        // (#1347), as the switch beside the inbox picker on the web.
        if (array_key_exists('showLabels', $patch)) {
            if (false === is_bool($patch['showLabels'])) {
                throw new MethodException('invalidProperties', '"showLabels" must be true or false.');
            }

            $preference->showLabels = $patch['showLabels'];
        }

        $this->applySending($user, $account, $preference, $patch);

        if (array_key_exists('sortOrder', $patch)) {
            if (false === is_int($patch['sortOrder']) || $patch['sortOrder'] < 0) {
                throw new MethodException('invalidProperties', '"sortOrder" is a position from 0.');
            }

            $positions[(int) $account->id] = $patch['sortOrder'];
        }

        $this->preferences->save($preference);
    }

    /**
     * Puts the moved mailboxes at the positions asked for, the others keeping
     * their order around them.
     *
     * @param array<int, int> $positions account id => wanted position
     */
    public function arrange(User $user, array $positions): void
    {
        if ([] === $positions) {
            return;
        }

        $ids  = array_map(static fn (array $entry): int => (int) $entry['account']->id, $this->preferences->listed($user));
        $rest = array_values(array_diff($ids, array_keys($positions)));
        asort($positions);

        foreach ($positions as $id => $position) {
            array_splice($rest, min($position, count($rest)), 0, [$id]);
        }

        $this->preferences->arrange($user, $rest);
    }

    /** @param array<string, mixed> $patch */
    private function applyColour(SharedMailboxPreference $preference, array $patch): void
    {
        if (array_key_exists('customColor', $patch) && null !== $patch['customColor']) {
            if (false === is_string($patch['customColor']) || 1 !== preg_match(Account::CUSTOM_COLOR_PATTERN, $patch['customColor'])) {
                throw new MethodException('invalidProperties', 'The colour is not a #rrggbb colour.');
            }

            $preference->colorIndex  = null;
            $preference->customColor = strtolower($patch['customColor']);

            return;
        }

        if (array_key_exists('colorIndex', $patch) && null !== $patch['colorIndex']) {
            $index = $patch['colorIndex'];

            if (false === is_int($index) || 0 > $index || SenderAvatarExtension::ACCOUNT_COLOURS <= $index) {
                throw new MethodException('invalidProperties', 'The colour is not one of the account palette.');
            }

            $preference->colorIndex  = $index;
            $preference->customColor = null;

            return;
        }

        // Both null, or the one set to null with no other: the owner's colour.
        if (array_key_exists('colorIndex', $patch) || array_key_exists('customColor', $patch)) {
            $preference->colorIndex  = null;
            $preference->customColor = null;
        }
    }

    /**
     * The name and signature to send with (#1004): only for a member who may
     * write from the mailbox, and the name only for one who may send.
     *
     * @param array<string, mixed> $patch
     */
    private function applySending(User $user, Account $account, SharedMailboxPreference $preference, array $patch): void
    {
        if (false === array_key_exists('senderName', $patch) && false === array_key_exists('signature', $patch)) {
            return;
        }

        $mode = $this->sending->modeFor($user, $account);

        if (array_key_exists('senderName', $patch)) {
            if (false === $mode->sends()) {
                throw new MethodException('forbidden', 'Only members who may send from the mailbox have a sender name for it.');
            }

            $name = trim(is_string($patch['senderName']) ? $patch['senderName'] : '');

            if (mb_strlen($name) > self::SENDER_NAME_MAX_LENGTH) {
                throw new MethodException('invalidProperties', sprintf('A sender name is at most %d characters.', self::SENDER_NAME_MAX_LENGTH));
            }

            $preference->senderName = '' === $name ? null : $name;
        }

        if (array_key_exists('signature', $patch)) {
            if (\App\Domain\Enum\Mail\SendRight::None === $mode) {
                throw new MethodException('forbidden', 'Only members who may write from the mailbox have a signature for it.');
            }

            $signature             = $this->signatures->sanitize(is_string($patch['signature']) ? $patch['signature'] : '');
            $preference->signature = '' === trim(strip_tags($signature, '<img>')) ? null : $signature;
        }
    }

    /** @return array{account: Account, rights: MailboxRights, preference: SharedMailboxPreference, hidden: bool}|null */
    private function entry(User $user, string $id): ?array
    {
        foreach ($this->preferences->listed($user) as $entry) {
            if ((string) $entry['account']->id === $id) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function object(User $user, Account $account, SharedMailboxPreference $preference, MailboxRights $rights, int $position): array
    {
        return [
            'id'             => (string) $account->id,
            // The owner's name for it, which `nickname` overrides.
            'name'           => (string) ($account->label ?? $account->email),
            'nickname'       => $preference->nickname,
            'colorIndex'     => $preference->colorIndex,
            'customColor'    => $preference->customColor,
            'hidden'         => $preference->hidden && false === $rights->alwaysVisible,
            'alwaysVisible'  => $rights->alwaysVisible,
            'sortOrder'      => $position,
            'unifiedInboxId' => null === $preference->inbox ? null : (string) $preference->inbox->id,
            'showLabels'     => $preference->showLabels,
            'sendMode'       => $this->sending->modeFor($user, $account)->value,
            'senderName'     => $preference->senderName,
            'signature'      => $preference->signature,
        ];
    }
}
