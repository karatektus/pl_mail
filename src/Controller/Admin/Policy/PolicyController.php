<?php

declare(strict_types=1);

namespace App\Controller\Admin\Policy;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Form\Admin\PolicyOverrideType;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use App\Repository\User\Group\GroupRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin → Team → Policies (#596): what everyone may use, what a group or one
 * person may use instead, and — for whoever is picked in "Explain for" — what
 * that comes to and why.
 *
 * One frame, every change answered by the frame again, so the explanation
 * column follows the value an administrator just changed. The person being
 * explained travels with each form as `explain`, or the frame would jump back
 * to the first user on every save.
 *
 * Like Groups, every route answers 404 while team features are off.
 */
#[Route('/admin/policies', name: 'app_admin_policy_')]
#[IsGranted('ROLE_ADMIN')]
final class PolicyController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly PolicySettingRepository $settings,
        private readonly GroupRepository         $groups,
        private readonly UserRepository          $users,
        private readonly PolicyEditor            $editor,
        private readonly PolicyResolver          $resolver,
        private readonly InstanceSwitches        $switches,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->assertTeamFeatures();

        return $this->renderFrame($request->query->getInt('explain'));
    }

    /** The value for everyone, from the select in a row. */
    #[Route('/{key}/everyone', name: 'everyone', methods: ['POST'])]
    public function everyone(Request $request, PolicyKey $key): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-policy');

        $this->set($key, $request->request->getString('value'));

        return $this->renderFrame($request->request->getInt('explain'));
    }

    /** A group's or a person's own value, from the modal. */
    #[Route('/{key}/override', name: 'override', methods: ['GET', 'POST'])]
    public function override(Request $request, PolicyKey $key): Response
    {
        $this->assertTeamFeatures();

        if (false === $key->isOverridable()) {
            throw $this->createNotFoundException();
        }

        $explain = $request->query->getInt('explain');
        $form    = $this->createForm(PolicyOverrideType::class, null, [
            'key'    => $key,
            'groups' => $this->groups->findAllOrdered(),
            'users'  => $this->users->findActiveOrderedByName(),
            'action' => $this->generateUrl('app_admin_policy_override', ['key' => $key->value, 'explain' => $explain]),
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            /** @var array{who: string, value: string} $data */
            $data = $form->getData();
            [$group, $user] = $this->owner($data['who']);

            $this->set($key, $data['value'], $group, $user);

            return $this->render('admin/policy/_saved.stream.html.twig', $this->frameData($explain), new Response(null, Response::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']));
        }

        return $this->render('admin/policy/_override.html.twig', [
            'form' => $form,
            'key'  => $key,
        ]);
    }

    /** Takes a group's or a person's own value away: they get the one above again. */
    #[Route('/{key}/clear/{owner}', name: 'clear', requirements: ['owner' => '[gu]:\d+'], methods: ['POST'])]
    public function clear(Request $request, PolicyKey $key, string $owner): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-policy');

        [$group, $user] = $this->owner($owner);
        $this->editor->clear($key, $group, $user);

        return $this->renderFrame($request->request->getInt('explain'));
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    private function set(PolicyKey $key, string $value, ?Group $group = null, ?User $user = null): void
    {
        try {
            $this->editor->set($key, $value, $group, $user);
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }
    }

    /**
     * "g:12" or "u:7", as the form and the chips name an owner.
     *
     * @return array{0: Group|null, 1: User|null}
     */
    private function owner(string $owner): array
    {
        [$kind, $id] = explode(':', $owner, 2) + [1 => ''];

        $found = match ($kind) {
            'g'     => $this->groups->find((int) $id),
            'u'     => $this->users->find((int) $id),
            default => null,
        };

        if (null === $found) {
            throw $this->createNotFoundException();
        }

        return $found instanceof Group ? [$found, null] : [null, $found];
    }

    private function renderFrame(int $explain): Response
    {
        return $this->render('admin/policy/_policies_frame.html.twig', $this->frameData($explain));
    }

    /**
     * @return array<string, mixed>
     */
    private function frameData(int $explain): array
    {
        $users   = $this->users->findActiveOrderedByName();
        $subject = null;

        foreach ($users as $candidate) {
            if ($candidate->id === $explain) {
                $subject = $candidate;
            }
        }

        $subject ??= $users[0] ?? null;

        // Every override, by key, for the chips in each row.
        $overrides = [];
        $everyone  = [];

        foreach ($this->settings->findAllWithOwners() as $setting) {
            if (true === $setting->isForEveryone()) {
                $everyone[$setting->key->value] = $setting->value;
            } else {
                $overrides[$setting->key->value][] = $setting;
            }
        }

        return [
            'keys'      => PolicyKey::listed(),
            'everyone'  => $everyone,
            'overrides' => $overrides,
            'users'     => $users,
            'subject'   => $subject,
            'effective' => null === $subject ? null : $this->resolver->for($subject),
            'domains'   => $everyone[PolicyKey::MailboxDomains->value] ?? '',
        ];
    }
}
