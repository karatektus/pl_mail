<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Mail\ManagedMailboxes;
use App\Service\Policy\MailboxCreationGuard;
use App\Service\Policy\PolicyResolver;
use App\Service\Template\OrganisationTemplates;
use App\Service\Template\SignaturePresets;
use App\Service\Settings\SettingsNavigation;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `feature_allowed('rules')` — whether the signed-in person's policy has a
 * feature on (#596), for the templates that offer it.
 * `settings_page_allowed('filters')` — the same, asked of a settings page.
 * `mailbox_adding_allowed()` — whether to offer "Add account" at all.
 * `mailbox_managed(account)`, `mailbox_server_editable(account)` — whether a
 * mailbox is held by an administrator, and whether its owner may still change
 * its server settings (#988).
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
        private readonly ManagedMailboxes $managed,
        private readonly OrganisationTemplates $organisationTemplates,
        private readonly SignaturePresets $signaturePresets,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('feature_allowed', $this->featureAllowed(...)),
            new TwigFunction('settings_page_allowed', $this->settingsPageAllowed(...)),
            new TwigFunction('mailbox_adding_allowed', $this->mailboxAddingAllowed(...)),
            new TwigFunction('mailbox_managed', $this->managed->isLocked(...)),
            new TwigFunction('mailbox_server_editable', $this->mailboxServerEditable(...)),
            new TwigFunction('template_picker_offered', $this->templatePickerOffered(...)),
            new TwigFunction('signature_fixed', $this->signatureFixed(...)),
        ];
    }

    public function featureAllowed(string $feature): bool
    {
        $user = $this->security->getUser();

        return false === $user instanceof User
            || true === $this->policies->allows($user, PolicyKey::from($feature));
    }

    /**
     * Whether the compose window has a template picker: the person may keep
     * templates of their own, or an administrator wrote some for them (#1059).
     */
    public function templatePickerOffered(): bool
    {
        $user = $this->security->getUser();

        return true === $this->featureAllowed(PolicyKey::Templates->value)
            || ($user instanceof User && [] !== $this->organisationTemplates->for($user));
    }

    /** Whether the person signs with their organisation's preset and may not change it (#1060). */
    public function signatureFixed(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && true === $this->signaturePresets->isFixed($user);
    }

    /** Whether "Add account" leads anywhere: adding is allowed and the limit not reached. */
    public function mailboxAddingAllowed(): bool
    {
        $user = $this->security->getUser();

        return false === $user instanceof User || true === $this->guard->mayAddAny($user);
    }

    public function mailboxServerEditable(Account $account): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && true === $this->managed->mayEditServer($user, $account);
    }

    public function settingsPageAllowed(string $slug): bool
    {
        $feature = $this->navigation->featureOf($slug);

        return null === $feature || true === $this->featureAllowed($feature->value);
    }
}
