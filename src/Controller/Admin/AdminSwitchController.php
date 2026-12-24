<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Mail\SharedMailboxReach;
use App\Controller\ChecksCsrf;
use App\Domain\DTO\Admin\AdminSwitch;
use App\Service\System\InstanceSwitches;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The switches in the headings of the Administration tree (#595).
 *
 * One endpoint for both, posting the state the switch should be in rather than
 * "toggle": a form submitted twice, or from a page that was open in two tabs,
 * then ends where the administrator meant it to and not back where it started.
 *
 * Back to the section the switch was pressed on, through the dashboard's own
 * fallback, so a Team page that turning team features off has just closed
 * opens the default instead of a page that no longer exists.
 */
#[Route('/admin/switches', name: 'app_admin_switch_')]
#[IsGranted('ROLE_ADMIN')]
final class AdminSwitchController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly InstanceSwitches $switches,
        private readonly SharedMailboxReach $reach,
    ) {
    }

    #[Route('/{switch}', name: 'set', requirements: ['switch' => 'team-features|developer-tools'], methods: ['POST'])]
    public function set(Request $request, AdminSwitch $switch): Response
    {
        $this->assertCsrf($request, sprintf('admin_switch_%s', $switch->value));

        $on = '1' === $request->request->get('on');

        // Switching team features off pauses every share at once (#1004).
        $before = AdminSwitch::TeamFeatures === $switch && false === $on ? $this->reach->snapshot() : [];

        match ($switch) {
            AdminSwitch::TeamFeatures   => $this->switches->setTeamFeatures($on),
            AdminSwitch::DeveloperTools => $this->switches->setDeveloperTools($on),
        };

        $this->reach->announceLost($before);

        $section = (string) $request->request->get('section', '');

        return $this->redirectToRoute('app_admin_dashboard', '' === $section ? [] : ['section' => $section]);
    }
}
