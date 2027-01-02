<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Domain\Enum\Ai\TranslationLanguage;
use App\Domain\Enum\AppLocale;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\SwipeAction;
use App\Domain\Enum\User\ClockFormat;
use App\Domain\Enum\User\ClockPlacement;
use App\Domain\Helper\TimezoneHelper;
use App\Entity\Ai\AiFeature;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Form\ApiTokenType;
use App\Form\Factory\AliasAddFormFactory;
use App\Form\Factory\ChangePasswordFormFactory;
use App\Repository\Calendar\BookingPage\BookingPageRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Calendar\CalendarShareLink\CalendarShareLinkRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Push\PushDelivery\PushDeliveryRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Repository\User\ApiToken\ApiTokenRepository;
use App\Repository\User\PushSubscription\PushSubscriptionRepository;
use App\Service\Label\LabelGroups;
use App\Service\Rule\FilterCopies;
use App\Service\Rule\MailboxRuleScopes;
use App\Service\AddressBook\AddressBookLister;
use App\Service\Ai\AiAssistant;
use App\Service\Calendar\Subscription\CalendarSourceLister;
use App\Service\Health\AccountHealthInspector;
use App\Service\Insight\InsightExtractorInterface;
use App\Service\Insight\InsightExtractorRegistry;
use App\Service\Label\LabelResolver;
use App\Service\Mail\InboxTabs;
use App\Service\Mail\NotifyScopes;
use App\Service\Policy\PolicyResolver;
use App\Service\Push\PushSubscriptionRegistry;
use App\Service\Settings\SettingsNavigation;
use App\Service\Settings\SettingsSearchIndex;
use App\Service\Template\TemplateLibrary;
use App\Service\User\ClockFormatResolver;
use App\Service\User\ProfileSectionViewData;
use App\Service\User\TwoFactor\SecuritySectionViewData;
use App\Service\User\UserTimezoneResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/settings', name: 'app_settings_')]
#[IsGranted('ROLE_USER')]
final class SettingsController extends AbstractController
{
    /**
     * There is no list of sections here any more: SettingsNavigation holds the
     * pages, and the route requirement on page() refuses anything else (#569).
     *
     * `health` is one of them, under Mail accounts, rather than a block on the
     * accounts page. It is not a settings pane — nothing on it is a preference —
     * but it is where the topbar indicator points and where the OAuth reconnect
     * returns to, so it needs a stable page of its own; and the problems it
     * lists are not all account problems (calendars, file-store connections and
     * abandoned background work appear there too), while a variable-height
     * alert stack at the top of the accounts page would push the account
     * controls below the fold on exactly the installs that have something wrong.
     */
    /**
     * One icon per AI feature, here rather than on the enum.
     *
     * AiFeature is domain vocabulary that workers and handlers read; a
     * CSS class on it would put a stylesheet's spelling inside the
     * thing that decides whether a model may be asked anything. Keyed by the
     * enum's own value so a feature added later fails loudly on this page
     * rather than rendering a row with no icon.
     */
    private const array AI_FEATURE_ICONS = [
        'search'       => 'sym sym-search',
        'categorise'   => 'sym sym-inbox',
        'writing_help' => 'sym sym-ai',
        'summary'      => 'sym sym-summary',
        'contact_help' => 'sym sym-contact-card',
        'translation'  => 'sym sym-translate',
    ];

    public function __construct(
        private readonly AccountRepository $accountRepository,
        private readonly LabelRepository   $labelRepository,
        private readonly CalendarRepository $calendarRepository,
        private readonly CalendarShareLinkRepository $shareLinkRepository,
        private readonly BookingPageRepository $bookingPageRepository,
        private readonly MailRuleRepository $mailRuleRepository,
        private readonly InboxTabs $inboxTabs,
        private readonly \App\Service\Mail\UnifiedInboxes $unifiedInboxes,
        private readonly PushSubscriptionRegistry $pushSubscriptionRegistry,
        private readonly PushSubscriptionRepository $pushSubscriptions,
        private readonly PushDeliveryRepository $pushDeliveries,
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly AliasAddFormFactory $aliasAddForms,
        private readonly ChangePasswordFormFactory $passwordForms,
        #[Autowire('%env(VAPID_PUBLIC_KEY)%')]
        private readonly string $vapidPublicKey,
        #[Autowire('%kernel.default_locale%')]
        private readonly string $defaultLocale,
        private readonly CalendarSourceLister $calendarSources,
        private readonly AddressBookLister $addressBooks,
        private readonly ProfileSectionViewData $profileSection,
        private readonly SecuritySectionViewData $securitySection,
        private readonly UserTimezoneResolver $timezones,
        private readonly ClockFormatResolver $clocks,
        private readonly AccountHealthInspector $healthInspector,
        private readonly MailboxRuleScopes $mailboxRuleScopes,
        private readonly FilterCopies $filterCopies,
        private readonly LabelGroups $labelGroups,
        private readonly InsightExtractorRegistry $insightExtractors,
        private readonly AiAssistant $ai,
        private readonly LabelResolver $labelResolver,
        private readonly TemplateLibrary $templateLibrary,
        private readonly NotifyScopes $notifyScopes,
        private readonly SettingsNavigation $navigation,
        private readonly PolicyResolver $policies,
        private readonly \App\Service\Layout\WorkspaceStore $workspaces,
    ) {
    }

    /**
     * /settings on its own opens the first page of the tree.
     *
     * A redirect rather than rendering Profile at this address, so the page
     * that is open always has its own URL: the tree marks the current page by
     * it, a saved setting redirects back to it, and the browser's back button
     * returns to it.
     *
     * The query string is ignored on purpose. Settings used to be addressed as
     * `?section=…`, and those links still exist in bookmarks and open tabs.
     * There is no map from old sections to new pages: every caller inside the
     * app was moved to app_settings_page when the pages changed, and a stale
     * bookmark landing on the first page is the answer an unknown section has
     * always had here.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirectToRoute('app_settings_page', ['page' => SettingsNavigation::DEFAULT_PAGE]);
    }

    /**
     * What the ⌘K palette searches, as JSON — see SettingsSearchIndex.
     *
     * Declared before page() although the two cannot collide — `search` is not
     * a page slug and the requirement refuses it — so a reader of the routes
     * finds the fixed path first.
     */
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(SettingsSearchIndex $index): JsonResponse
    {
        return $this->json(['entries' => $index->entries()]);
    }

    /**
     * One settings page.
     *
     * GET only. Several pages share their path with the endpoint that saves
     * them — POST /settings/profile, /settings/appearance, /settings/disposal
     * and others were there first — and the method is what tells the two apart.
     */
    #[Route('/{page}', name: 'page', requirements: ['page' => SettingsNavigation::PAGE_REQUIREMENT], methods: ['GET'])]
    public function page(Request $request, string $page): Response
    {
        $current = $this->navigation->page($page);

        if (null === $current) {
            throw $this->createNotFoundException();
        }

        // A page of a feature the person's policy has off (#596).
        $feature = $this->navigation->featureOf($current->slug);
        $viewer  = $this->getUser();

        if (null !== $feature && $viewer instanceof User && false === $this->policies->allows($viewer, $feature)) {
            throw $this->createAccessDeniedException();
        }

        // The template still calls the open page `section`, which is what every
        // include on it was written against.
        $section = $current->slug;

        // Unread and All Mail are opt-in: their labels are created hidden and
        // switched on in this list, which they can only be if they exist. No
        // sync and no mail action has a reason to create them, so they are
        // created the first time the list is opened.
        $user = $this->getUser();

        if ('labels' === $section && $user instanceof User) {
            $this->labelResolver->userSystemLabel(LabelRole::Unread, $user);
            $this->labelResolver->userSystemLabel(LabelRole::AllMail, $user);
        }

        // The user's own arrangement, not the alphabet.
        //
        // This list is drag-reorderable, and AccountController::reorder()
        // re-renders it with findForUserOrdered() — so dragging a row produced
        // a list in sortOrder that snapped back to alphabetical on the next
        // load. The order is also what "primary" means (position 0, see
        // AccountCreator::resequence()), which made the first row and the
        // primary account two different rows on any install where the two
        // orderings disagree.
        $manageableAccounts = $this->accountRepository->findForUserOrdered($this->getUser());

        return $this->render('settings/index.html.twig', [
            'section'            => $section,
            'navigation'         => $this->navigation->areas(),
            'currentPage'        => $current,
            'currentArea'        => $this->navigation->areaOf($current),
            'manageableAccounts' => $manageableAccounts,
            // The filters name rows of the merged label list (#1347), as
            // MailRuleController::pickableLabels() offers them.
            'labels'             => 'filters' === $section && $user instanceof User
                ? [...$this->labelRepository->findRoleLabelsForUser($user), ...$this->labelGroups->firstLabels($user)]
                : $this->labelRepository->findForUserTreeOrdered($this->getUser()),
            'calendars'          => $this->calendarRepository->findForUser($this->getUser()),
            'rules'              => $rules = $this->mailRuleRepository->findForUserOrdered($this->getUser()),
            // Where each of the reader's filters runs (#1347), for its row.
            'runsOn'             => 'filters' === $section ? $this->filterCopies->runsOn($rules) : [],
            // The shared mailboxes whose own rules the reader edits (#1016),
            // only where the Filters section draws them.
            'mailboxRuleSections' => 'filters' === $section && $user instanceof User
                ? $this->mailboxRuleScopes->sections($user)
                : [],
            // "Create a filter from this message" lands here with the message
            // it came from, and the editor frame opens on that draft. Only an
            // id: MailRuleController::new() checks it belongs to the reader.
            // A link to one mailbox's share editor (#1105): an app, or
            // AccountShareController::access() reached as a page. Only one of
            // the reader's own accounts; the template opens it only where the
            // account's menu offers Share, so an id of anything else opens
            // nothing.
            'shareAccount'       => 'accounts' === $section && $request->query->getInt('share') > 0
                ? array_values(array_filter(
                    $manageableAccounts,
                    static fn (Account $account): bool => $account->id === $request->query->getInt('share'),
                ))[0] ?? null
                : null,
            'filterFromMessage'  => 'filters' === $section && $request->query->getInt('from_message') > 0
                ? $request->query->getInt('from_message')
                : null,
            // Only the Categories section draws them, and every other settings
            // page would otherwise pay a read for a list it never shows. Every
            // tab, switched off or not, in the reader's order.
            'categoryTabs'       => 'categories' === $section && $user instanceof User
                ? $this->inboxTabs->managedFor($user)
                : [],
            // The unified inboxes and where each account is listed (#265),
            // only where they are drawn, like the tabs above.
            ...$this->inboxesSectionData($section, $user),
            // The notification switches, for the same reason only where they
            // are drawn: the tabs and the labels, each a read (#369).
            'notifySwitches'     => 'notifications' === $section && $user instanceof User
                ? $this->notifyScopes->offeredTo($user)
                : ['inbox' => [], 'labels' => []],
            // What the tab icon can count (#662): the account groups to pick
            // from, and whether there is more than one workspace to tell
            // apart. Each row is drawn only when it offers a choice.
            'tabIconGroups'      => 'notifications' === $section && $user instanceof User
                ? $this->unifiedInboxes->shown($user)
                : [],
            'tabIconWorkspaces'  => 'notifications' === $section && $user instanceof User
                ? \count($this->workspaces->load($user)->all)
                : 0,
            'apiTokens'          => $this->apiTokenRepository->findForUser($this->getUser()),
            'apiTokenForm'       => $this->createForm(ApiTokenType::class)->createView(),
            // A refused profile save forwards here with its form, so the page
            // comes back whole with the errors on it — see ProfileController.
            ...$this->profileSection->build(
                $this->getUser(),
                $request->attributes->get('profileForm') instanceof FormInterface
                    ? $request->attributes->get('profileForm')
                    : null,
            ),
            ...$this->securitySectionData($section, $request),
            ...$this->calendarSectionData($section),
            ...$this->contactsSectionData($section),
            ...$this->sharingSectionData($section),
            ...$this->notificationsSectionData($section),
            'aliasForms'         => $this->aliasAddForms->forAccounts($manageableAccounts),
            'vapidPublicKey'     => $this->vapidPublicKey,
            'locales'            => AppLocale::cases(),
            'activeLocale'       => AppLocale::tryFromRequest($this->getUser()->locale)
                ?? AppLocale::tryFromRequest($this->defaultLocale)
                ?? AppLocale::English,
            ...$this->regionSectionData($section),
            ...$this->composeSectionData($section),
            ...$this->healthSectionData($section),
            ...$this->insightsSectionData($section),
            ...$this->aiSectionData($section),
            ...$this->templatesSectionData($section),
            ...$this->swipeActionsSectionData($section),
        ]);
    }

    /**
     * The choices the swipe selects offer, for the Layout & controls page only. Every case
     * the enum has and nothing else, so purge, which is not a case, is never
     * offered (see SwipeAction).
     *
     * @return array<string, mixed>
     */
    private function swipeActionsSectionData(string $section): array
    {
        if ('layout' !== $section) {
            return [];
        }

        return ['swipeChoices' => SwipeAction::cases()];
    }

    /**
     * The health report, and only when that section is on screen.
     *
     * The same rule the section methods below follow, and it earns its keep
     * more than most: this is the one call on the page that reads the failure
     * transport, which means deserialising envelopes rather than counting rows.
     * Paying that on the labels tab would be paying it on every settings visit.
     *
     * The infrastructure half is asked for only for an admin — see
     * AccountHealthInspector::abandonedWork() on why the queue is not a
     * per-user question — so a non-admin never triggers that read at all.
     *
     * @return array<string, mixed>
     */
    /**
     * The template tree, for its own section only — like every other section's
     * data here, so the other seventeen pages do not pay for two queries they
     * draw nothing from.
     *
     * @return array<string, mixed>
     */
    private function templatesSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('templates' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'templateTree' => $this->templateLibrary->tree($user),
        ];
    }

    private function healthSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('health' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'healthReport' => $this->healthInspector->inspect($user, $this->isGranted('ROLE_ADMIN')),
        ];
    }

    /**
     * Where calendars can be subscribed from, and only when that section is on
     * screen — asking the driver registry about every account is cheap but not
     * free, and nothing else on this page shows it.
     *
     * Built by CalendarSourceLister rather than by a rule here, so this page
     * and CalendarSettingsController's Turbo Stream cannot disagree about which
     * accounts carry calendars.
     *
     * @return array<string, mixed>
     */
    private function calendarSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('calendars' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'calendarAccounts'    => $this->calendarSources->accountsFor($user),
            'calendarConnections' => $this->calendarSources->connectionsFor($user),
        ];
    }

    /**
     * The contacts connections and their address books, for their own section
     * only — built by AddressBookLister so the first render and every stream
     * after it agree.
     *
     * @return array<string, mixed>
     */
    private function contactsSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('contacts' !== $section || false === $user instanceof User) {
            return [];
        }

        return $this->addressBooks->sectionFor($user);
    }

    /**
     * The two public-URL lists, and only when that section is on screen.
     *
     * Both are fetch-joined reads over rows almost every install has none of,
     * so the cost is small — but it is the same rule the two methods around
     * this one follow, and one exception is how a settings page ends up making
     * eleven queries to render one tab.
     *
     * @return array<string, mixed>
     */
    private function sharingSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('sharing' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'shareLinks'   => $this->shareLinkRepository->findForUser($user),
            'bookingPages' => $this->bookingPageRepository->findForUser($user),
        ];
    }

    /**
     * The user's registered devices and what last happened to each, and only
     * when the Notifications section is on screen.
     *
     * Two queries rather than one join, deliberately. A subscription with no
     * delivery yet — every device between registering and its first
     * PushVerification — has to appear in the list saying so, and a join would
     * either drop it or need an outer join whose null half means the same
     * thing the missing key already means. The device ids come back keyed, so
     * the template looks each one up rather than searching a list.
     *
     * This is the user's own view of the same table /admin/push reads, scoped
     * to them: the admin sees who could not be reached across the install, the
     * user sees whether their own phone is being reached, which is the question
     * that gets asked as "notifications stopped working".
     *
     * @return array<string, mixed>
     */
    private function notificationsSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('notifications' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'pushDevices'    => $this->pushSubscriptions->findForUser($user),
            'lastDeliveries' => $this->pushDeliveries->lastDeliveryPerDevice((int) $user->id),
        ];
    }

    /**
     * Only when Language & region is on screen: grouped() walks every IANA
     * identifier, which is not work to do for whoever opened the Labels page.
     *
     * @return array<string, mixed>
     */
    private function regionSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('region' !== $section || false === $user instanceof User) {
            return [];
        }

        $zone = $this->timezones->resolve($user);
        $now  = new \DateTimeImmutable('now', $zone);

        return [
            'timezoneGroups'  => TimezoneHelper::grouped(),
            'activeTimezone'  => $user->timezone,
            'defaultTimezone' => $this->timezones->defaultZone()->getName(),
            // Rendered here rather than in the template so the sample is
            // unambiguously the picked zone, not whatever Twig is currently set
            // to — the point of the line is to let someone check their choice.
            'currentTime'     => $now->format('H:i'),

            // The clock picker, which belongs beside the zone: the two together
            // are "what time is it, and how is it written". Its samples are
            // rendered here for the same reason the line above is — a sample
            // formatted by the template would be formatted by the setting it is
            // supposed to be demonstrating, so every option would read the same.
            'clockOptions'    => [
                ClockFormat::Twelve->value     => $now->format(ClockFormat::Twelve->time()),
                ClockFormat::TwentyFour->value => $now->format(ClockFormat::TwentyFour->time()),
            ],
            'activeClock'     => $this->clocks->chosen($user)?->value,
            'clockPlacements' => ClockPlacement::cases(),
            'activeClockPlacement' => $user->clockPlacement,
            'defaultClock'    => $now->format(
                ClockFormat::forLocale(AppLocale::tryFromRequest($user->locale)
                    ?? AppLocale::tryFromRequest($this->defaultLocale))->time(),
            ),
        ];
    }

    /**
     * The compose behaviour card's answers, for the Compose page only. They
     * sat in the General section's data while that card lived there.
     *
     * @return array<string, mixed>
     */
    private function composeSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('compose' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            // Folded is the default, so anything but a stored false reads as
            // true — the same absent-key convention the setting itself keeps.
            'forwardQuoteCollapsed' => false !== $user->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, true),
            'sendFeedback'          => (string) $user->getSetting(
                User::SETTING_COMPOSE_SEND_FEEDBACK,
                User::SEND_FEEDBACK_OPTIMISTIC,
            ),
        ];
    }

    /**
     * The insight extractors as the settings card renders them, and only when
     * that section is on screen — the rule every method around this one
     * follows.
     *
     * Rendered FROM THE REGISTRY, which is the promise
     * InsightExtractorInterface makes: an extractor added next release appears
     * here without this method, the template, or anything else changing. The
     * rows are plain arrays rather than the extractor objects so the template
     * touches presentation only — key, icon, and whether this user has left it
     * on.
     *
     * @return array<string, mixed>
     */
    private function insightsSectionData(string $section): array
    {
        $user = $this->getUser();

        if ('insights' !== $section || false === $user instanceof User) {
            return [];
        }

        return [
            'insightExtractors' => array_map(
                fn (InsightExtractorInterface $extractor): array => [
                    'key'     => $extractor::key(),
                    'icon'    => $extractor->icon(),
                    'enabled' => $this->insightExtractors->isEnabledFor($user, $extractor::key()),
                ],
                $this->insightExtractors->all(),
            ),
        ];
    }

    /**
     * The three AI features as the settings cards render them, and only when
     * that section is on screen — the rule every method around this one
     * follows, and one this needs more than most: building it off-section
     * would put a read of ai_settings on every settings tab, and
     * AiSettingsRepository::current() goes through findOneBy(), which issues
     * SQL every time rather than being answered from the identity map.
     *
     * BOTH ANSWERS PER FEATURE, because the card renders them differently. A
     * feature the ADMINISTRATOR has switched off shows a muted line instead of
     * a control — a switch that silently does nothing is worse than no switch —
     * and a feature they have switched on shows this person's own answer.
     *
     * Plain arrays rather than enum cases, the way insightsSectionData() hands
     * over plain rows: the template touches presentation only.
     *
     * @return array<string, mixed>
     */
    private function aiSectionData(string $section): array
    {
        $user = $this->getUser();

        // The Search page holds one of the features too: search by meaning.
        if (false === in_array($section, ['ai', 'mail-search'], true) || false === $user instanceof User) {
            return [];
        }

        $preferences = $user->aiPreferences;

        // Read once and asked three times. AiSettingsRepository::current() goes
        // through findOneBy(), which issues SQL every call, so three
        // isEnabledFor() calls would be three queries for one card.
        $settings = $this->ai->settings();
        $locale   = $this->container->get('request_stack')->getCurrentRequest()?->getLocale() ?? $this->defaultLocale;

        return [
            'aiFeatures' => array_map(
                fn (AiFeature $feature): array => [
                    'key'     => $feature->value,
                    'icon'    => self::AI_FEATURE_ICONS[$feature->value],
                    'adminOn' => $settings->enabledFor($feature),
                    'enabled' => $preferences->allows($feature),
                ],
                AiFeature::cases(),
            ),
            'aiReplyContext' => $preferences->replyContext,
            'aiAboutMe'      => $preferences->aboutMe,
            'aiSystemPrompt' => $preferences->systemPrompt,
            // The reader's choice, null while it follows the interface language,
            // and the languages in the order of their names on this page. The
            // request's locale, which is the one the translate endpoint and the
            // message page resolve the default from: the select must not name
            // a language the translation does not go into.
            'aiTranslateInto'        => $preferences->translateInto,
            'aiTranslateIntoDefault' => TranslationLanguage::forInterface($locale),
            'aiTranslationLanguages' => TranslationLanguage::sortedFor($locale),
        ];
    }

    /**
     * The Security section's parameters, and only when that section is on
     * screen.
     *
     * Building it is not free of consequence: opening the enrolment panel
     * stages a fresh TOTP secret, and it renders the QR. Neither should happen
     * because somebody opened Settings on the Labels tab.
     *
     * @return array<string, mixed>
     */
    private function securitySectionData(string $section, Request $request): array
    {
        if ('security' !== $section) {
            return [];
        }

        // Read once, straight out of the flash bag — see the note on
        // TwoFactorController about why recovery codes travel this way.
        $codes = $request->getSession()->getFlashBag()->get(TwoFactorController::FLASH_BACKUP_CODES);

        return [
            // The password card, which is a peer of the 2FA one rather than
            // part of it — hence a variable here and not a key inside
            // SecuritySectionViewData, whose subject is the second factor and
            // whose namespace says so.
            'passwordForm' => $this->passwordForms->create()->createView(),
            ...$this->securitySection->build(
                $this->getUser(),
                $request,
                [] === $codes ? null : array_values((array) $codes),
            ),
        ];
    }

    /**
     * Settings → Unified inboxes (#265): the reader's inboxes in order, and
     * which one each account is listed in, keyed by account id.
     *
     * And where plMail opens (#1403): the places to choose from — the
     * inboxes the sidebar shows (not an empty Other), then the label rows,
     * indented — and the one chosen.
     *
     * @return array{unifiedInboxes: list<\App\Entity\Mail\UnifiedInbox>, inboxOfAccount: array<int, list<int>>, startInboxes: list<\App\Entity\Mail\UnifiedInbox>, startLabels: list<\App\Domain\DTO\Label\LabelGroup>, startMailbox: string}
     */
    private function inboxesSectionData(string $section, mixed $user): array
    {
        if ('inboxes' !== $section || false === $user instanceof User) {
            return ['unifiedInboxes' => [], 'inboxOfAccount' => [], 'startInboxes' => [], 'startLabels' => [], 'startMailbox' => ''];
        }

        return [
            'unifiedInboxes' => $this->unifiedInboxes->all($user),
            'inboxOfAccount' => $this->unifiedInboxes->membership($user),
            'startInboxes'   => $this->unifiedInboxes->shown($user),
            'startLabels'    => $this->labelGroups->flattened($user, merged: true),
            'startMailbox'   => $user->startMailbox->value(),
        ];
    }
}
