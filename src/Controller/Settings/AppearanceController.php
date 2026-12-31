<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\LogoMotif;
use App\Domain\Enum\Theme\LogoStyle;
use App\Domain\Helper\AppIconStorage;
use App\Domain\Helper\CustomFontStorage;
use App\Domain\Helper\CustomLogoStorage;
use App\Domain\Helper\FontFile;
use App\Domain\Helper\SvgSanitizer;
use App\Entity\Embeddable\Appearance;
use App\Entity\User\User;
use App\Service\Appearance\LogoIcons;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/settings/appearance', name: 'app_appearance_')]
#[IsGranted('ROLE_USER')]
final class AppearanceController extends AbstractController
{
    use ChecksCsrf;

    private const array ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%kernel.project_dir%/var/uploads/backgrounds')]
        private readonly string                 $backgroundDirectory,
    ) {
    }

    #[Route('', name: 'update', methods: ['POST'])]
    public function update(Request $request): JsonResponse
    {
        // `ajax` is the layout's meta-tag token, which the Stimulus controller
        // sends as X-CSRF-Token. These four went without one on the grounds
        // that a forged request "only rewrites the user's own colours" — but
        // that includes a background upload and a whole theme import, and a
        // state-changing POST that anyone's page can fire is the thing
        // StateChangingPostsNeedCsrfTest exists to refuse.
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $payload = $request->toArray();

        $user->appearance->applyArray($payload);
        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }


    /**
     * Keeps the installed app's PNGs, as this user's browser drew them (#141).
     *
     * The appearance pane draws the chosen icon into four PNGs on a canvas
     * when a logo is picked, and any page does when the current choice's are
     * missing (see app_icons.js); this stores them, for this user only. Why
     * the browser draws them rather than the server is in AppIconStorage.
     *
     * Nothing the browser says is taken on trust: the choice has to be one
     * the routes can name, and each file a PNG of exactly its size and small
     * (AppIconStorage::isAcceptable()). A drawing version that is not this
     * server's means the page was loaded before a deploy changed the drawing:
     * 409, and the page's next load draws the current one.
     */
    #[Route('/app-icons', name: 'app_icons', methods: ['POST'])]
    public function appIcons(Request $request, AppIconStorage $storage, LogoIcons $icons): Response
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $choice = $this->appIconChoice($user, $request->request->getString('motif'), $request->request->getString('paint'));

        if (null === $choice) {
            return new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($icons->version() !== $request->request->getString('version')) {
            return new Response(null, Response::HTTP_CONFLICT);
        }

        $pngs = [];

        foreach (array_keys(AppIconStorage::ICONS) as $name) {
            $file  = $request->files->get($name);
            $bytes = $file instanceof UploadedFile && true === $file->isValid() ? (string) file_get_contents($file->getPathname()) : '';

            if (false === $storage->isAcceptable($name, $bytes)) {
                return new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $pngs[$name] = $bytes;
        }

        $storage->store((string) $user->id, $choice, $icons->version(), $pngs);

        // Which choice was kept: several uploads can be in flight (a pick, and
        // the layout drawing a missing one), and the answer says which is which.
        return $this->json(['choice' => $choice]);
    }

    /**
     * The user's own logo, as an SVG (#48).
     *
     * Kept only after SvgSanitizer has cut it down to a drawing, and worn at
     * once: uploading a logo is choosing it. The previous upload goes, since
     * only one is ever offered. The page reloads the pane afterwards, and the
     * layout then draws the installed app's PNGs from it the way it does for
     * any choice whose PNGs are missing.
     *
     * A refusal says why in a sentence (`message`) rather than a key: the pane
     * shows it as it is, and the three reasons ask for three different fixes.
     */
    #[Route('/logo', name: 'logo_upload', methods: ['POST'])]
    public function uploadLogo(Request $request, SvgSanitizer $sanitizer, CustomLogoStorage $logos, TranslatorInterface $translator): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $file = $request->files->get('logo');

        if (false === $file instanceof UploadedFile || false === $file->isValid()) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.logo.custom.error_missing')], Response::HTTP_BAD_REQUEST);
        }

        if ($file->getSize() > SvgSanitizer::MAX_BYTES) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.logo.custom.error_size')], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $svg = $sanitizer->sanitize((string) file_get_contents($file->getPathname()));

        if (null === $svg) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.logo.custom.error_type')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->appearance->logoCustom       = $logos->store((string) $user->id, $svg);
        $user->appearance->logoCustomActive = true;

        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * Forget the uploaded logo, and go back to the motif it was worn over,
     * which was kept underneath all along (Appearance::$logoCustom).
     */
    #[Route('/logo/remove', name: 'logo_remove', methods: ['POST'])]
    public function removeLogo(Request $request, CustomLogoStorage $logos): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $logos->deleteAllFor((string) $user->id);

        $user->appearance->logoCustom       = null;
        $user->appearance->logoCustomActive = false;

        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * The user's own interface font (#1378).
     *
     * Kept only when its own bytes say it is a single font (FontFile), and
     * worn at once: uploading a font is choosing it, as with the logo. The
     * previous upload goes, since only one is ever offered. The face chosen
     * before stays underneath, for the phone apps and for any character the
     * font has no glyph for.
     *
     * A refusal says why in a sentence (`message`), which the pane shows as
     * it is.
     */
    #[Route('/font', name: 'font_upload', methods: ['POST'])]
    public function uploadFont(Request $request, CustomFontStorage $fonts, TranslatorInterface $translator): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $file = $request->files->get('font');

        if (false === $file instanceof UploadedFile || false === $file->isValid()) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.typography.custom.error_missing')], Response::HTTP_BAD_REQUEST);
        }

        if ($file->getSize() > CustomFontStorage::MAX_BYTES) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.typography.custom.error_size')], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $bytes = (string) file_get_contents($file->getPathname());
        $font  = FontFile::inspect($bytes);

        if (null === $font) {
            return $this->json(['ok' => false, 'message' => $translator->trans('settings.appearance.typography.custom.error_type')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->appearance->fontCustom         = $fonts->store((string) $user->id, $bytes, $font);
        $user->appearance->fontCustomName     = self::fontName($file->getClientOriginalName());
        $user->appearance->fontCustomVariable = $font->variable;
        $user->appearance->fontCustomActive   = true;

        $this->entityManager->flush();

        // The stack is on <html>, which a Turbo visit does not rewrite, so the
        // pane sets it from here before it reloads.
        return $this->json(['ok' => true, 'stack' => $user->appearance->fontStack()]);
    }

    /** Forget the uploaded font, and go back to the face kept underneath it. */
    #[Route('/font/remove', name: 'font_remove', methods: ['POST'])]
    public function removeFont(Request $request, CustomFontStorage $fonts): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $fonts->deleteAllFor((string) $user->id);

        $user->appearance->fontCustom         = null;
        $user->appearance->fontCustomName     = null;
        $user->appearance->fontCustomVariable = false;
        $user->appearance->fontCustomActive   = false;

        $this->entityManager->flush();

        return $this->json(['ok' => true, 'stack' => $user->appearance->fontStack()]);
    }

    /**
     * The uploaded font, to its owner only.
     *
     * The name carries the file's hash, so the answer can be kept for a year
     * without asking again; `private`, because it is one person's file and a
     * shared cache has no business holding it.
     */
    #[Route('/font/{name}', name: 'font_show', requirements: ['name' => CustomFontStorage::FILE_PATTERN], methods: ['GET'])]
    public function showFont(string $name, CustomFontStorage $fonts): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $path = $user->appearance->fontCustom === $name ? $fonts->pathFor((string) $user->id, $name) : null;

        if (null === $path) {
            throw $this->createNotFoundException();
        }

        // The extension is the format FontFile found when the file was kept.
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'font/' . pathinfo($name, PATHINFO_EXTENSION));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, max-age=31536000, immutable');

        return $response;
    }

    #[Route('/background', name: 'background_upload', methods: ['POST'])]
    public function uploadBackground(Request $request): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $file = $request->files->get('background');

        if (false === $file instanceof UploadedFile) {
            return $this->json(['ok' => false, 'error' => 'appearance.background.missing'], Response::HTTP_BAD_REQUEST);
        }

        if (false === in_array($file->getMimeType(), self::ALLOWED_MIME, true)) {
            return $this->json(['ok' => false, 'error' => 'appearance.background.type'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $directory = $this->userDirectory((int) $user->id);

        if (false === is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        $previous = $user->appearance->backgroundFile;

        if (null !== $previous && true === is_file($directory.'/'.$previous)) {
            unlink($directory.'/'.$previous);
        }

        $filename = sprintf('%s.%s', Uuid::v7()->toRfc4122(), $file->guessExtension() ?? 'jpg');
        $file->move($directory, $filename);

        $user->appearance->backgroundFile = $filename;
        $user->appearance->backgroundKind = BackgroundKind::Custom;

        $this->entityManager->flush();

        return $this->json([
            'ok'  => true,
            'url' => $this->generateUrl('app_appearance_background_show', ['filename' => $filename]),
        ]);
    }

    #[Route('/background/{filename}', name: 'background_show', requirements: ['filename' => '[0-9a-f\-]+\.[a-z]{3,4}'], methods: ['GET'])]
    public function showBackground(string $filename): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($user->appearance->backgroundFile !== $filename) {
            throw $this->createNotFoundException();
        }

        $path = $this->userDirectory((int) $user->id).'/'.$filename;

        if (false === is_file($path)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path);
        $response->setPublic();
        $response->setMaxAge(31536000);

        return $response;
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    public function export(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $response = new Response(
            json_encode($user->appearance->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'plmail-theme.json'),
        );

        return $response;
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $payload = $request->toArray();

        if (1 !== ($payload['version'] ?? null)) {
            return $this->json(['ok' => false, 'error' => 'appearance.import.version'], Response::HTTP_BAD_REQUEST);
        }

        $user->appearance->applyArray($payload);
        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }

    #[Route('/reset', name: 'reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $user->appearance->applyArray(new Appearance()->toArray());
        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * The name an uploaded font is shown by: the file's own, without its
     * extension, on one line and short enough for its column. Null for a
     * file whose name leaves nothing, which the pane shows by its label alone.
     */
    private static function fontName(string $original): ?string
    {
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', pathinfo($original, PATHINFO_FILENAME)));

        return '' === $name ? null : mb_substr($name, 0, 64);
    }

    private function userDirectory(int $userId): string
    {
        return sprintf('%s/%d', $this->backgroundDirectory, $userId);
    }

    /**
     * The choice a PNG upload is for, as AppIconStorage keeps it, or null for
     * one the routes cannot name: a motif and a paint, or `custom` and the
     * hash of this user's own uploaded logo, and no other hash.
     */
    private function appIconChoice(User $user, string $motif, string $paint): ?string
    {
        if (Appearance::CUSTOM_LOGO === $motif) {
            return null !== $user->appearance->logoCustom && $paint === $user->appearance->logoCustom
                ? LogoIcons::customChoice($paint)
                : null;
        }

        $logoMotif = LogoMotif::tryFrom($motif);

        if (null === $logoMotif || false === in_array($paint, LogoMotif::paintWires(), true)) {
            return null;
        }

        return LogoIcons::choice($logoMotif, LogoStyle::tryFrom($paint));
    }
}
