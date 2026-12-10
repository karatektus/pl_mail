<?php

declare(strict_types=1);

namespace App\Controller\Admin\Template;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Template\MailTemplate;
use App\Entity\User\User;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Service\Mail\MailBodySanitizer;
use App\Service\System\InstanceSwitches;
use App\Service\Template\OrganisationTemplates;
use App\Service\Template\TemplateEditorViewData;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin → Team → Templates & signatures (#981): the organisation templates
 * (#1059), written for one group or for everyone.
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
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->assertTeamFeatures();

        return $this->render('admin/template/_templates_frame.html.twig', [
            'audiences' => $this->organisation->all(),
        ]);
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
