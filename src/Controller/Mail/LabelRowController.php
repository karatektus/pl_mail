<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Mail\LabelColor;
use App\Domain\Helper\LabelPathKey;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Label\LabelGroupCounts;
use App\Service\Label\LabelGroups;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A row of the merged label list as one reader sees it (#1347).
 *
 * The row is several labels, each its mailbox's, and a label's colour and
 * whether it is shown are the mailbox's for everybody who reads it. What is
 * the reader's is their own look for the row: a colour over the labels', and
 * whether it is in their list at all. Those are kept with the reader, by
 * path (User::labelRow()), and this is where they are set. Each mailbox's
 * label is still edited in its own dialog, linked from here.
 *
 * Answers with the label lists redrawn, as every label change does
 * (LabelController::labelListsStream()).
 */
#[IsGranted('ROLE_USER')]
#[Route('/labels/row', name: 'app_label_row_')]
final class LabelRowController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly LabelGroups            $groups,
        private readonly LabelGroupCounts       $counts,
        private readonly LabelRepository        $labels,
        private readonly EntityManagerInterface $em,
        private readonly FormFactoryInterface   $forms,
    ) {
    }

    #[Route('', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        $user  = $this->user();
        $path  = $request->query->getString('path');
        $group = $this->groups->byPath($user, $path);

        if (null === $group) {
            throw $this->createNotFoundException();
        }

        $look = $user->labelRow($group->pathKey);

        // Named "label" so the colour field is drawn as the label dialog's
        // swatches (_label_color_widget in the modal form theme).
        $form = $this->forms->createNamedBuilder('label', data: $look, options: [
            'action' => $this->generateUrl('app_label_row_edit', ['path' => $group->path]),
        ])
            ->add('color', ChoiceType::class, [
                'label'       => 'label.row.color',
                'help'        => 'label.row.color_help',
                'choices'     => LabelColor::choices(),
                'required'    => false,
                'expanded'    => true,
                'placeholder' => 'label.row.color_labels',
                'choice_attr' => static fn (?string $value): array => ['data-swatch' => $value ?? 'none'],
            ])
            ->add('hidden', CheckboxType::class, [
                'label'    => 'label.row.hidden',
                'help'     => 'label.row.hidden_help',
                'required' => false,
            ])
            ->getForm();

        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            /** @var array{color: ?string, hidden: ?bool} $data */
            $data = $form->getData();

            $user->setLabelRow($group->pathKey, $data['color'], true === $data['hidden']);
            $this->em->flush();

            return $this->listsStream($user, 'label.row.saved');
        }

        return $this->render('label/_row.html.twig', [
            'form'  => $form->createView(),
            'group' => $group,
        ]);
    }

    /** Back into the list, from Settings' list of hidden rows; the colour is kept. */
    #[Route('/show', name: 'show', methods: ['POST'])]
    public function show(Request $request): Response
    {
        $user = $this->user();

        $this->assertCsrf($request, 'label_row_show');

        $key = LabelPathKey::of($request->request->getString('key'));

        $user->setLabelRow($key, $user->labelRow($key)['color'], false);
        $this->em->flush();

        return $this->listsStream($user, 'label.row.shown', settings: true);
    }

    private function listsStream(User $user, string $toast, bool $settings = false): Response
    {
        // Both were read before the change, with the old look.
        $this->groups->reset();
        $this->counts->reset();

        $body = $this->renderView('label/_lists.stream.html.twig', [
            'toastMessage'   => $toast,
            'labels'         => $this->labels->findForUserTreeOrdered($user),
            'refreshSidebar' => false,
        ]);

        if (true === $settings) {
            $body .= $this->renderView('settings/labels/_view.stream.html.twig');
        }

        return new Response($body, headers: ['Content-Type' => 'text/vnd.turbo-stream.html']);
    }

    private function user(): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
