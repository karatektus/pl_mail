<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Domain\Enum\AppLocale;
use App\Domain\Enum\Mail\DocumentFormat;
use App\Domain\Helper\InlineDisposition;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Repository\Mail\MessagePart\MessagePartRepository;
use App\Repository\User\User\UserRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Appearance\PublicAppearanceResolver;
use App\Service\Mail\Document\AppPreviewGrant;
use App\Service\Mail\Document\DocumentPreviewer;
use App\Service\Mail\Document\UnreadableDocument;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The attachment viewer's page for an app's WebView (#1404).
 *
 * The web viewer's readers and templates (_document_body), without the web
 * around them: no toolbar, no modal, no session. The app draws its own title
 * bar and download button, and opens the page with the URL
 * AttachmentPreview/get handed it.
 *
 * WHO MAY SEE IT
 * --------------
 * The grant in the path (AppPreviewGrant) names a user and an attachment and
 * runs out. Every request here — the page, a sheet, a picture inside the
 * document — reads it again and asks again whether that user may read the
 * attachment's mailbox, as MailboxVoter::READ decides for the web. A grant
 * for a person since suspended or removed, or whose share was taken back, is
 * a 404 from the next request on, not when the grant expires. The firewall
 * here is `security: false`, as the inline pictures' is, because the
 * WebView holds no session and starting one for it would be a cookie the app
 * never asked for.
 *
 * Every refusal is the same 404, so the page tells nobody whether a grant was
 * forged, expired or simply about somebody else's mail.
 *
 * WHAT THE APP CHOOSES
 * --------------------
 * `theme` (light or dark; left out, the user's own theme), `lang` (one of
 * the app's languages; left out, the user's), `textSize` (a percentage,
 * 50–200, as the app's own text size setting). `sheet` is the workbook sheet,
 * which the page's own tabs set.
 */
final class AppPreviewController extends AbstractController
{
    public function __construct(
        private readonly AppPreviewGrant                   $grants,
        private readonly UserRepository                    $users,
        private readonly MessagePartRepository             $parts,
        private readonly UserAuthorizationCheckerInterface $authorization,
        private readonly DocumentPreviewer                 $documents,
        private readonly PublicAppearanceResolver          $appearance,
        private readonly LocaleSwitcher                    $localeSwitcher,
    ) {}

    #[Route('/app-preview/{grant}', name: 'app_preview_page', methods: ['GET'], requirements: ['grant' => '[0-9a-f.]+'])]
    public function page(string $grant, Request $request): Response
    {
        [$user, $part] = $this->granted($grant);

        $format = DocumentFormat::of($part->contentType, $part->filename) ?? throw new NotFoundHttpException();
        $asked  = AppLocale::tryFrom((string) $request->query->get('lang', ''));
        $locale = null === $asked ? ($user->locale ?? 'en') : $asked->value;

        // Both: the switcher for the translator and the dates, the request for
        // the page's `lang` and everything else that reads it.
        $this->localeSwitcher->setLocale($locale);
        $request->setLocale($locale);

        try {
            $preview = $this->documents->preview($part, $format, max(0, $request->query->getInt('sheet')), $locale);
        } catch (UnreadableDocument) {
            $preview = null;
        }

        $theme    = $request->query->get('theme');
        $textSize = min(200, max(50, $request->query->getInt('textSize', 100)));

        // What the app chose, carried by the sheet tabs so a second sheet
        // looks like the first.
        $carried = array_filter([
            'theme'    => in_array($theme, ['light', 'dark'], true) ? $theme : null,
            'lang'     => $request->query->has('lang') ? $locale : null,
            'textSize' => 100 !== $textSize ? $textSize : null,
        ], static fn (mixed $value): bool => null !== $value);

        $response = $this->render('app_preview/page.html.twig', [
            'part'       => $part,
            'format'     => $format,
            'preview'    => $preview,
            'grant'      => $grant,
            'carried'    => $carried,
            'textSize'   => $textSize,
            'appearance' => $this->appearance->forOwner($user),
            'dark'       => match ($theme) {
                'dark'  => true,
                'light' => false,
                default => null,
            },
        ]);

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** A picture inside the document, as AttachmentController::documentImage serves it. */
    #[Route('/app-preview/{grant}/image', name: 'app_preview_image', methods: ['GET'], requirements: ['grant' => '[0-9a-f.]+'])]
    public function image(string $grant, Request $request): Response
    {
        [, $part] = $this->granted($grant);

        $image = $this->documents->image($part, (string) $request->query->get('name', '')) ?? throw new NotFoundHttpException();

        $response = new Response($image['bytes']);
        $response->headers->set('Content-Type', $image['type']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', InlineDisposition::SANDBOX_CSP);
        $response->setPrivate();
        $response->setMaxAge(AppPreviewGrant::LIFETIME);

        return $response;
    }

    /**
     * The user and the attachment a grant names, if it is still good and
     * they may still read it; a 404 otherwise.
     *
     * @return array{User, MessagePart}
     */
    private function granted(string $grant): array
    {
        $named = $this->grants->read($grant) ?? throw new NotFoundHttpException();
        $user  = $this->users->find($named['user']);
        $part  = $this->parts->find($named['part']);

        if (
            false === $user instanceof User
            || false === $part instanceof MessagePart
            || true === $user->isDeleted()
            || true === $user->isDeactivated
            || true === $user->mailboxHolder
            || true === $part->sealed
            || false === $this->authorization->isGrantedForUser($user, MailboxVoter::READ, $part)
        ) {
            throw new NotFoundHttpException();
        }

        return [$user, $part];
    }
}
