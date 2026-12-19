<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Domain\DTO\Admin\AdminGroup;
use App\Domain\DTO\Admin\AdminSection;
use App\Domain\DTO\Admin\AdminSwitch;
use App\Service\Demo\DemoMode;
use App\Service\System\InstanceSwitches;

/**
 * The shape of Administration: three headed groups and the sections in each
 * (#595).
 *
 * ── Why groups ──────────────────────────────────────────────────────────────
 * Administration was one list of seventeen entries, where the settings an
 * install is run by (who can sign in, which address it answers on, which
 * providers it talks to) sat between pages only somebody chasing a fault opens
 * — query timings, the database, backfills, the log. The two audiences barely
 * overlap. Admin is the first; Developer tools is the second, listed only while
 * its switch is on; Team holds what an install that works as a team needs on
 * top, and exists only while that switch is on.
 *
 * ── Why the address stays /admin?section={slug} ─────────────────────────────
 * Every link into Administration already has it, the e2e specs included, and
 * a group is navigation in the way a settings area is: moving a section to
 * another group should not move its address. The sections' own frames keep
 * their routes for the same reason.
 *
 * ── What decides whether a section is shown ─────────────────────────────────
 * Two questions with different answers, asked by the dashboard, the tree and
 * ⌘K alike so that the three cannot disagree:
 *
 *   reachable() — may this section be opened at all? Not on a normal install
 *                 for the demo's statistics, and not while team features are
 *                 off for anything in Team: off means off, not hidden.
 *   listed()    — does the tree offer it? Reachable, and for Developer tools
 *                 the switch on. That switch hides; it does not forbid.
 */
final class AdminNavigation
{
    /** Where /admin opens: the live panels, which are what an administrator comes to look at. */
    public const string DEFAULT_SECTION = 'system';

    private const string GROUP_ADMIN     = 'admin';
    private const string GROUP_TEAM      = 'team';
    private const string GROUP_DEVELOPER = 'developer';
    private const string SECTION_DEMO    = 'demo';

    /**
     * The table: group key => [switch or null, [slug => [icon, keywords key or null]]].
     *
     * Section labels are `admin.nav.<slug with _>` and group labels
     * `admin.nav.group.<key>`, derived rather than listed, as SettingsNavigation
     * derives its own. The one exception is the demo's page, whose label key
     * predates the table (`admin.nav.demo_stats`).
     *
     * Admin runs from people to the install: who signs in, then what the
     * install is reached at and talks to, then what is kept and run.
     * Developer tools runs from what is measured to what is destroyed, with
     * Reset last for the reason it was last before: everything above it reads
     * or repairs, and it deletes.
     *
     * Team fills as its pages arrive: Groups (#979), Policies (#596),
     * Mailboxes (#597), Templates & signatures (#981), Organisation sign-ins
     * (#1083).
     */
    private const array TABLE = [
        self::GROUP_ADMIN => [null, [
            'users'           => ['fa-solid fa-users', 'admin.search.keywords.users'],
            'address'         => ['fa-solid fa-globe', 'admin.search.keywords.address'],
            'system-mail'     => ['fa-solid fa-paper-plane', 'admin.search.keywords.system_mail'],
            'integrations'    => ['fa-solid fa-plug', 'admin.search.keywords.integrations'],
            'sso'             => ['fa-solid fa-key', 'admin.search.keywords.sso'],
            'push'            => ['fa-solid fa-bell', 'admin.search.keywords.push'],
            'ai'              => ['fa-solid fa-wand-magic-sparkles', 'admin.search.keywords.ai'],
            'sender-pictures' => ['fa-solid fa-circle-user', 'admin.search.keywords.sender_pictures'],
            'backup'          => ['fa-solid fa-box-archive', 'admin.search.keywords.backup'],
            'updates'         => ['fa-solid fa-arrows-rotate', 'admin.search.keywords.updates'],
            'system'          => ['fa-solid fa-heart-pulse', 'admin.search.keywords.system'],
        ]],
        self::GROUP_TEAM => [AdminSwitch::TeamFeatures, [
            'groups'          => ['fa-solid fa-user-group', 'admin.search.keywords.groups'],
            'policies'        => ['fa-solid fa-shield-halved', 'admin.search.keywords.policies'],
            'mailboxes'       => ['fa-solid fa-inbox', 'admin.search.keywords.mailboxes'],
            'templates'       => ['fa-solid fa-pen-nib', 'admin.search.keywords.templates'],
            'sign-ins'        => ['fa-solid fa-building-shield', 'admin.search.keywords.sign_ins'],
        ]],
        self::GROUP_DEVELOPER => [AdminSwitch::DeveloperTools, [
            'performance'     => ['fa-solid fa-stopwatch', 'admin.search.keywords.performance'],
            'database'        => ['fa-solid fa-database', 'admin.search.keywords.database'],
            'backfills'       => ['fa-solid fa-screwdriver-wrench', 'admin.search.keywords.backfills'],
            'logs'            => ['fa-solid fa-scroll', 'admin.search.keywords.logs'],
            'insight-reports' => ['fa-solid fa-flag', 'admin.search.keywords.insight_reports'],
            self::SECTION_DEMO => ['fa-solid fa-user-clock', null],
            'reset'           => ['fa-solid fa-eraser', 'admin.search.keywords.reset'],
        ]],
    ];

    /** @var list<AdminGroup>|null */
    private ?array $groups = null;

    public function __construct(
        private readonly InstanceSwitches $switches,
        private readonly DemoMode         $demoMode,
    ) {
    }

    /**
     * Every group with every section, in tree order, whatever the switches say.
     *
     * @return list<AdminGroup>
     */
    public function groups(): array
    {
        if (null !== $this->groups) {
            return $this->groups;
        }

        $groups = [];

        foreach (self::TABLE as $groupKey => [$switch, $sections]) {
            $built = [];

            foreach ($sections as $slug => [$icon, $keywordsKey]) {
                $built[] = new AdminSection(
                    slug:        $slug,
                    groupKey:    $groupKey,
                    labelKey:    self::SECTION_DEMO === $slug
                        ? 'admin.nav.demo_stats'
                        : sprintf('admin.nav.%s', str_replace('-', '_', $slug)),
                    icon:        $icon,
                    keywordsKey: $keywordsKey,
                );
            }

            $groups[] = new AdminGroup(
                key:      $groupKey,
                labelKey: sprintf('admin.nav.group.%s', $groupKey),
                switch:   $switch,
                sections: $built,
            );
        }

        return $this->groups = $groups;
    }

    /** The section behind a slug, or null for one the table does not have. */
    public function section(string $slug): ?AdminSection
    {
        foreach ($this->groups() as $group) {
            foreach ($group->sections as $section) {
                if ($slug === $section->slug) {
                    return $section;
                }
            }
        }

        return null;
    }

    /**
     * The section an address opens.
     *
     * An unknown slug, and a section that may not be opened right now — the
     * demo's statistics on a normal install, a Team page while team features
     * are off — open the default, like any other address that leads nowhere.
     * A hidden developer page is not among them: that switch takes the entry
     * out of the tree, not the page off the server.
     */
    public function opened(string $slug): AdminSection
    {
        $section = $this->section($slug);

        if (null !== $section && $this->reachable($section)) {
            return $section;
        }

        return $this->section(self::DEFAULT_SECTION)
            ?? throw new \LogicException(sprintf('The default admin section "%s" is not in the table.', self::DEFAULT_SECTION));
    }

    /** May the section be opened at all, by address as much as from the tree? */
    public function reachable(AdminSection $section): bool
    {
        if (self::SECTION_DEMO === $section->slug && false === $this->demoMode->isEnabled()) {
            return false;
        }

        if (self::GROUP_TEAM === $section->groupKey && false === $this->switches->teamFeatures()) {
            return false;
        }

        return true;
    }

    /** Does the tree, and ⌘K, offer the section? */
    public function listed(AdminSection $section): bool
    {
        if (false === $this->reachable($section)) {
            return false;
        }

        return self::GROUP_DEVELOPER !== $section->groupKey || $this->switches->developerTools();
    }

    /** Whether a group's switch is on. A group without one is always on. */
    public function switchedOn(AdminGroup $group): bool
    {
        return match ($group->switch) {
            null                         => true,
            AdminSwitch::TeamFeatures    => $this->switches->teamFeatures(),
            AdminSwitch::DeveloperTools  => $this->switches->developerTools(),
        };
    }

    /** The group a section belongs to. Only asked with a section section() returned. */
    public function groupOf(AdminSection $section): AdminGroup
    {
        foreach ($this->groups() as $group) {
            if ($section->groupKey === $group->key) {
                return $group;
            }
        }

        throw new \LogicException(sprintf('Admin section "%s" names group "%s", which the table does not have.', $section->slug, $section->groupKey));
    }
}
