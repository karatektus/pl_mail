<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Domain\Enum\Mail\AutoAdvance;
use App\Domain\Enum\Mail\SenderPictureKind;
use App\Domain\Enum\Mail\SidebarRow;
use App\Domain\Enum\User\ClockFormat;
use App\Domain\Enum\User\ClockPlacement;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\QueueSenderPicturesMessage;
use App\Repository\System\SenderPictureSettings\SenderPictureSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The catalogue settings kept on the user that no JMAP object carries (#1132):
 * the clock, the sidebar, "always show images", the sender picture sources,
 * "skip read" for notifications, and what the reading pane shows after the open
 * conversation leaves the list (#856), and whether they send reactions (#1151).
 *
 * Each path takes what the web's own control takes and nothing else — the
 * vocabularies are the same enums the settings controllers check against —
 * and writes the same property they write.
 *
 * Paths: clock, clockPlacement, sidebarPeek, sidebarAccountDots,
 * sidebarMore.<row>, alwaysShowImages, senderPicture.<kind>, notifySkipRead,
 * autoAdvance, sendReactions.
 */
final readonly class UserBackend implements SettingsBackend
{
    public function __construct(
        private SenderPictureSettingsRepository $senderPictureSettings,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function prefix(): string
    {
        return 'user';
    }

    public function read(User $user, string $path): mixed
    {
        [$name, $key] = $this->split($path);

        return match ($name) {
            'clock'              => $this->storedClock($user),
            'clockPlacement'     => $user->clockPlacement->value,
            'sidebarPeek'        => $user->sidebarPeek,
            'sidebarAccountDots' => $user->sidebarAccountDots,
            'sidebarMore'        => in_array(SidebarRow::tryFrom((string) $key), $user->sidebarMoreRows, true),
            'alwaysShowImages'   => $user->alwaysShowImages,
            'senderPicture'      => null !== ($kind = $this->kind($key)) && $user->allowsSenderPicture($kind),
            'notifySkipRead'     => $user->notifySkipsRead,
            'autoAdvance'        => $user->autoAdvance->value,
            'sendReactions'      => $user->sendReactions,
            default              => null,
        };
    }

    public function default(string $path): mixed
    {
        return $this->read(new User(), $path);
    }

    public function accepts(User $user, string $path, mixed $value): bool
    {
        [$name, $key] = $this->split($path);

        return match ($name) {
            'clock'          => null === $value || (is_string($value) && null !== ClockFormat::tryFrom($value)),
            'clockPlacement' => is_string($value) && null !== ($placement = ClockPlacement::tryFrom($value)) && ClockPlacement::Sidebar !== $placement,
            'sidebarMore'    => is_bool($value) && null !== ($row = SidebarRow::tryFrom((string) $key)) && false === $row->isPinned(),
            'senderPicture'  => is_bool($value) && null !== $this->kind($key),
            'autoAdvance'    => is_string($value) && null !== AutoAdvance::tryFrom($value),
            'sidebarPeek', 'sidebarAccountDots', 'alwaysShowImages', 'notifySkipRead', 'sendReactions' => is_bool($value),
            default          => false,
        };
    }

    public function write(User $user, string $path, mixed $value): void
    {
        [$name, $key] = $this->split($path);

        switch ($name) {
            case 'clock':
                $user->setSetting(User::SETTING_CLOCK, $value);
                break;
            case 'clockPlacement':
                // Pins the sidebar clock's own answer before the placement
                // moves, as ClockController does: a legacy "sidebar"
                // placement is where that answer used to come from.
                $user->mailSidebarClock = $user->mailSidebarClock;
                $user->clockPlacement   = ClockPlacement::from((string) $value);
                break;
            case 'sidebarPeek':
                $user->sidebarPeek = (bool) $value;
                break;
            case 'sidebarAccountDots':
                $user->sidebarAccountDots = (bool) $value;
                break;
            case 'sidebarMore':
                $row  = SidebarRow::from((string) $key);
                $rows = array_values(array_filter($user->sidebarMoreRows, static fn (SidebarRow $other): bool => $other !== $row));
                $user->setSidebarMoreRows(true === $value ? [...$rows, $row] : $rows);
                break;
            case 'alwaysShowImages':
                $user->alwaysShowImages = (bool) $value;
                break;
            case 'senderPicture':
                $this->writeSenderPicture($user, SenderPictureKind::from((string) $key), (bool) $value);
                break;
            case 'notifySkipRead':
                $user->notifySkipsRead = (bool) $value;
                break;
            case 'autoAdvance':
                $user->autoAdvance = AutoAdvance::from((string) $value);
                break;
            case 'sendReactions':
                $user->sendReactions = (bool) $value;
                break;
        }
    }

    public function unavailable(User $user, string $path): ?string
    {
        [$name] = $this->split($path);

        if ('senderPicture' === $name && false === $this->senderPictureSettings->lookupsEnabled()) {
            return 'settings.sender_pictures.admin_off';
        }

        return null;
    }

    /** The format chosen, or null for "follow the language" — what the page's select shows. */
    private function storedClock(User $user): ?string
    {
        $stored = $user->getSetting(User::SETTING_CLOCK);

        return is_string($stored) && null !== ClockFormat::tryFrom($stored) ? $stored : null;
    }

    private function kind(?string $key): ?SenderPictureKind
    {
        $kind = SenderPictureKind::tryFrom((string) $key);

        return null !== $kind && true === in_array($kind, SenderPictureKind::lookups(), true) ? $kind : null;
    }

    /**
     * As SenderPictureSettingsController: a source switched on queues the
     * look-ups for the mail already there. Flushed first, so the worker that
     * takes the message reads the switch as on.
     */
    private function writeSenderPicture(User $user, SenderPictureKind $kind, bool $on): void
    {
        $switchedOn = $on && false === $user->allowsSenderPicture($kind);
        $user->allowSenderPicture($kind, $on);

        if (true === $switchedOn && null !== $user->id) {
            $this->entityManager->flush();
            $this->bus->dispatch(new QueueSenderPicturesMessage($user->id));
        }
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function split(string $path): array
    {
        $parts = explode('.', $path, 2);

        return [$parts[0], $parts[1] ?? null];
    }
}
