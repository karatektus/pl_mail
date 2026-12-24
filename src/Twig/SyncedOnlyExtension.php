<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Settings\SyncedOnlyState;
use App\Entity\User\User;
use App\Service\Settings\SyncedOnly;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `synced_only_calendars()` and `synced_only_contacts()`: the state of the two
 * switches of #912. Functions, because each section is rendered both by the
 * page and by the stream that redraws it, and both would have to pass it.
 */
final class SyncedOnlyExtension extends AbstractExtension
{
    public function __construct(
        private readonly SyncedOnly $syncedOnly,
        private readonly Security   $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('synced_only_calendars', fn (): SyncedOnlyState => $this->syncedOnly->calendars($this->user())),
            new TwigFunction('synced_only_contacts', fn (): SyncedOnlyState => $this->syncedOnly->contacts($this->user())),
        ];
    }

    private function user(): User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : throw new \LogicException('The settings are drawn for a signed-in user.');
    }
}
