<?php

declare(strict_types=1);

namespace App\Controller\Admin\Group;

use App\Service\Mail\SharedMailboxReach;
use App\Controller\ChecksCsrf;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Form\Admin\GroupFormType;
use App\Repository\User\Group\GroupRepository;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin → Team → Groups (#979): naming groups and putting people in them.
 *
 * Shaped like the user list beside it — a frame with the list, a modal for
 * the form, and every change answered by the whole list as a Turbo Stream —
 * so the two pages an administrator uses together behave alike.
 *
 * Every route answers 404 while team features are off, not only the page in
 * the tree: off means the feature is not there, and a bookmarked form that
 * still saved would be a way around the switch.
 */
#[Route('/admin/groups', name: 'app_admin_group_')]
#[IsGranted('ROLE_ADMIN')]
final class GroupController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly GroupRepository        $groups,
        private readonly InstanceSwitches       $switches,
        private readonly EntityManagerInterface $entityManager,
        private readonly SharedMailboxReach     $reach,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->assertTeamFeatures();

        return $this->render('admin/group/_groups_frame.html.twig', [
            'groups' => $this->groups->findAllOrdered(),
        ]);
    }

    #[Route('/create', name: 'form_create', methods: ['GET', 'POST'])]
    #[Route('/{id}/edit', name: 'form_edit', methods: ['GET', 'POST'])]
    public function form(Request $request, ?Group $group = null): Response
    {
        $this->assertTeamFeatures();

        $isNew = null === $group;
        $group ??= new Group('');

        // Read before the form writes to the group: a group that followed
        // single sign-on when the form was drawn showed its members disabled,
        // so nothing that came back for them is the administrator's choice.
        $followedSso = $group->followsSso();

        $form = $this->createForm(GroupFormType::class, $group, [
            'action' => true === $isNew
                ? $this->generateUrl('app_admin_group_form_create')
                : $this->generateUrl('app_admin_group_form_edit', ['id' => $group->id]),
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            // Read before the members change: somebody taken out may lose a
            // shared mailbox the group reached (#1004).
            $before = $this->reach->snapshot();

            // A group that follows single sign-on gets its members from the
            // provider, so ticks sent for one — a new group given a claim
            // value, whose list was still enabled — are not applied.
            if (false === $followedSso && false === $group->followsSso()) {
                /** @var iterable<User> $chosen */
                $chosen = $form->get('members')->getData() ?? [];
                $this->applyMembers($group, [...$chosen]);
            }

            $this->entityManager->persist($group);
            $this->entityManager->flush();

            $this->reach->announceLost($before);

            return $this->listResponse();
        }

        return $this->render('admin/group/_form.html.twig', [
            'group' => $group,
            'isNew' => $isNew,
            'form'  => $form,
        ]);
    }

    /**
     * Deleting a group takes nothing from its members but the group: their
     * accounts, their own access and their other groups stay. Whatever the
     * group itself was given goes with it, which the confirmation says.
     */
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Group $group): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-group-delete-' . $group->id);

        $before = $this->reach->snapshot();

        $this->entityManager->remove($group);
        $this->entityManager->flush();

        $this->reach->announceLost($before);

        return $this->listResponse();
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    /**
     * @param list<User> $chosen
     */
    private function applyMembers(Group $group, array $chosen): void
    {
        foreach ($group->users() as $user) {
            if (false === in_array($user, $chosen, true)) {
                $group->removeMember($user);
            }
        }

        foreach ($chosen as $user) {
            $group->addMember($user);
        }
    }

    private function listResponse(): Response
    {
        return $this->render('admin/group/_saved.stream.html.twig', [
            'groups' => $this->groups->findAllOrdered(),
        ], new Response(null, Response::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']));
    }
}
