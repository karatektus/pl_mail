<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\User;
use App\Service\Policy\MailboxCreationGuard;
use App\Service\Policy\PolicyResolver;
use App\Service\Settings\SettingsNavigation;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `feature_allowed('rules')` — whether the signed-in person's policy has a
 * feature on (#596), for the templates that offer it.
 * `settings_page_allowed('filters')` — the same, asked of a settings page.
 * `mailbox_adding_allowed()` — whether to offer "Add account" at all.
 *
 * Functions rather than controller variables for the reason AiAvailability
 * gives: the controls they hide — the calendar in the app menu, the template
 * button in the composer — are drawn from partials that several routes and
 * streams include, and a variable threaded through some of them is a
 * strict_variables 500 on the others. The server refuses the action either
 * way; this only keeps a control from being offered that would be refused.
 */
final class PolicyExtension extends AbstractExtension
{
    public function __construct(
        private readonly PolicyResolver     $policies,
        private readonly SettingsNavigation $navigation,
        private readonly Security           $security,
        private readonly MailboxCreationGuard $guard,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('feature_allowed', $this->featureAllowed(...)),
            new TwigFunction('settings_page_allowed', $this->settingsPageAllowed(...)),
            new TwigFunction('mailbox_adding_allowed', $this->mailboxAddingAllowed(...)),
        ];
    }

    public function featureAllowed(string $feature): bool
    {
        $user = $this->security->getUser();

        return false === $user instanceof User
            || true === $this->policies->allows($user, PolicyKey::from($feature));
    }

    /** Whether "Add account" leads anywhere: adding is allowed and the limit not reached. */
    public function mailboxAddingAllowed(): bool
    {
        $user = $this->security->getUser();

        return false === $user instanceof User || true === $this->guard->mayAddAny($user);
    }

    public function settingsPageAllowed(string $slug): bool
    {
        $feature = $this->navigation->featureOf($slug);

        return null === $feature || true === $this->featureAllowed($feature->value);
    }
}
