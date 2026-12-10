<?php

declare(strict_types=1);

namespace App\Controller\Admin\Template;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Template\MailTemplate;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Service\Mail\MailBodySanitizer;
use App\Service\System\InstanceSwitches;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\SignatureImporter;
use App\Service\Template\OrganisationTemplates;
use App\Service\Template\SignaturePresets;
use App\Service\Template\TemplateEditorViewData;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin → Team → Templates & signatures (#981): the organisation templates
 * (#1059) and signature presets (#1060), each for one group or for everyone.
 *
 * A preset is written in the Settings signature editor
 * (settings/_signature_editor.html.twig), with this controller's routes; the
 * list shows every preset filled in for the person picked in "Preview for",
 * the admin by default, and which of them that person signs with.
 *
 * Written in the editor a person writes their own in
 * (settings/templates/_editor.html.twig), handed this controller's routes and
 * "For" in place of the folder tree. Its preview and date example stay the
 * Settings ones: they render as whoever asks, which here is the
 * administrator — the nearest thing to a reader there is.
 *
 * Like the other Team pages, every route answers 404 while team features are
 * off.
 */
#[Route('/admin/templates', name: 'app_admin_templates_')]
#[IsGranted('ROLE_ADMIN')]
final class OrganisationTemplateController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    private const int NAME_LENGTH = 255;

    public function __construct(
        private readonly OrganisationTemplates  $organisation,
        private readonly MailTemplateRepository $templates,
        private readonly TemplateEditorViewData $editorData,
        private readonly MailBodySanitizer      $sanitizer,
        private readonly EntityManagerInterface $em,
        private readonly InstanceSwitches       $switches,
        private readonly TranslatorInterface    $translator,
        private readonly SignaturePresets       $presets,
        private readonly SignatureImporter      $importer,
        private readonly UserRepository         $users,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->assertTeamFeatures();

        return $this->render('admin/template/_templates_frame.html.twig', [
            'audiences' => $this->organisation->all(),
        ] + $this->presetData($request->query->getInt('person')));
    }

    // ── Signature presets ─────────────────────────────────────────────────────

    #[Route('/signature/{audience}', name: 'preset_edit', requirements: ['audience' => 'everyone|group:\d+'], methods: ['GET'])]
    public function editPreset(string $audience): Response
    {
        $this->assertTeamFeatures();
        $this->audience($audience);

        return $this->render('admin/template/_preset_editor.html.twig', [
            'audience' => $audience,
            'label'    => $this->audienceLabel($audience),
            'preset'   => $this->presets->byAudience()[$audience] ?? null,
        ]);
    }

    /** Sets a preset, or — empty, or with `remove` — takes it away. */
    #[Route('/signature/{audience}', name: 'preset_save', requirements: ['audience' => 'everyone|group:\d+'], methods: ['POST'])]
    public function savePreset(Request $request, string $audience): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-signature-preset');

        $group = $this->audience($audience);
        $body  = true === $request->request->getBoolean('remove')
            ? ''
            : $this->importer->import($request->request->getString('signature'))->html;

        $this->presets->save($group, $body);

        return $this->renderTurboStream('admin/template/_preset_saved.stream.html.twig', [
            'toastMessage' => '' === $body ? 'admin.templates.presets.removed' : 'admin.templates.presets.saved',
        ] + $this->presetData($request->request->getInt('person')));
    }

    /** The editor's "HTML" view, as Settings → Signature has it: the source as it would be stored. */
    #[Route('/signature/preview', name: 'preset_preview', methods: ['POST'], priority: 1)]
    public function previewPreset(Request $request): JsonResponse
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-signature-preset-preview');

        return new JsonResponse($this->importer->import($request->request->getString('signature'))->toArray());
    }

    #[Route('/new', name: 'new', methods: ['GET'])]
    public function new(Request $request): Response
    {
        $this->assertTeamFeatures();

        $template = new MailTemplate();

        if (false === $this->organisation->file($template, $request->query->getString('for', OrganisationTemplates::PLACE_EVERYONE))) {
            $this->organisation->file($template, OrganisationTemplates::PLACE_EVERYONE);
        }

        return $this->editor($template);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function edit(int $id): Response
    {
        return $this->editor($this->organisationTemplate($id));
    }

    #[Route('/cancel', name: 'cancel', methods: ['GET'])]
    public function cancel(): Response
    {
        return $this->render('admin/template/_editor_empty.html.twig');
    }

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'template_save');

        $id       = $request->request->getString('id');
        $template = '' === $id ? new MailTemplate() : $this->organisationTemplate((int) $id);

        if (false === $this->organisation->file($template, $request->request->getString('location'))) {
            throw $this->createNotFoundException();
        }

        $name = $this->line($request->request->get('name'));

        $template->name    = $name;
        $template->subject = '' === ($subject = $this->line($request->request->get('subject'))) ? null : $subject;
        $template->body    = $this->sanitizer->sanitizeFragment($request->request->getString('body'));

        if ('' === $name) {
            return $this->editor($template, ['settings.templates.error.name_required'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (null === $template->id) {
            $this->em->persist($template);
        }

        $this->em->flush();

        return $this->saved('settings.templates.saved');
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, int $id): Response
    {
        $template = $this->organisationTemplate($id);
        $this->assertCsrf($request, 'template_delete' . $template->id);

        $this->em->remove($template);
        $this->em->flush();

        return $this->saved('settings.templates.deleted');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    /**
     * Everything the presets list draws: every audience, its preset filled in
     * for one person, and which one that person signs with.
     *
     * @return array<string, mixed>
     */
    private function presetData(int $personId): array
    {
        $users  = $this->users->findActiveOrderedByName();
        $person = $this->currentUser();

        foreach ($users as $candidate) {
            if ($candidate->id === $personId) {
                $person = $candidate;
            }
        }

        $address = null;

        foreach ($person->accounts as $account) {
            $address ??= $account->displayAddress ?? $account->email;
        }

        $filled = [];

        foreach ($this->presets->byAudience() as $key => $preset) {
            $filled[$key] = $this->presets->fill($preset->body, $person, $address);
        }

        $applies = $this->presets->for($person);

        return [
            'presetAudiences' => $this->organisation->all(),
            'filled'          => $filled,
            'users'           => $users,
            'person'          => $person,
            'applies'         => null === $applies ? null : (null === $applies->group ? OrganisationTemplates::PLACE_EVERYONE : sprintf('group:%d', $applies->group->id)),
            'fixed'           => $this->presets->isFixed($person),
        ];
    }

    /** The group an audience key names, null for everyone; 404 for neither. */
    private function audience(string $key): ?Group
    {
        $place = $this->organisation->place($key);

        if (null === $place) {
            throw $this->createNotFoundException();
        }

        return $place[0];
    }

    private function audienceLabel(string $key): string
    {
        $group = $this->audience($key);

        return null === $group ? $this->translator->trans('admin.templates.everyone') : $group->name;
    }

    /** One organisation template, never a person's own. */
    private function organisationTemplate(int $id): MailTemplate
    {
        $this->assertTeamFeatures();

        $template = $this->templates->find($id);

        if (null === $template || false === $template->isOrganisation) {
            throw $this->createNotFoundException();
        }

        return $template;
    }

    /**
     * @param list<string> $errors translation keys
     */
    private function editor(MailTemplate $template, array $errors = [], int $status = Response::HTTP_OK): Response
    {
        $places = [];

        foreach ($this->organisation->all() as $audience) {
            $places[] = [
                'key'   => $audience->key(),
                'label' => null === $audience->group
                    ? $this->translator->trans('admin.templates.everyone')
                    : $audience->group->name,
            ];
        }

        return $this->render('settings/templates/_editor.html.twig', [
            'template'   => $template,
            'errors'     => $errors,
            'location'   => null === $template->group ? OrganisationTemplates::PLACE_EVERYONE : sprintf('group:%d', $template->group->id),
            'places'     => $places,
            'placeLabel' => 'admin.templates.for',
            // A signature named by account belongs to one person; for everyone
            // there is only "the reader's own", the automatic choice.
            'signatureChoices' => [],
            'routes'     => [
                'save'      => $this->generateUrl('app_admin_templates_save'),
                'cancel'    => $this->generateUrl('app_admin_templates_cancel'),
                'delete'    => null === $template->id ? null : $this->generateUrl('app_admin_templates_delete', ['id' => $template->id]),
                'duplicate' => null,
            ],
        ] + $this->editorData->build($this->currentUser(), $template), new Response(status: $status));
    }

    /** Redraw the list, close the editor, say what happened. */
    private function saved(string $toastMessage): Response
    {
        return $this->renderTurboStream('admin/template/_saved.stream.html.twig', [
            'audiences'    => $this->organisation->all(),
            'toastMessage' => $toastMessage,
        ]);
    }

    /** A single line of text out of a form, as Settings → Templates keeps one. */
    private function line(mixed $value): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')));

        return mb_substr($text, 0, self::NAME_LENGTH);
    }

    private function currentUser(): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
