<?php

declare(strict_types=1);

namespace App\Service\Appearance;

use App\Domain\Enum\Theme\BackgroundKind;
use App\Entity\Embeddable\Appearance;
use App\Entity\User\User;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Takes the default look from an administrator and gives it to an account
 * (#1304). See DefaultLook for why it is copied both times.
 */
final readonly class DefaultLooks
{
    /** Beside the users' own directories, which are numbers. */
    private const string DIRECTORY = 'default';

    public function __construct(
        private DefaultLookRepository  $looks,
        private EntityManagerInterface $entityManager,
        #[Autowire('%kernel.project_dir%/var/uploads/backgrounds')]
        private string                 $backgroundDirectory,
    ) {
    }

    /** Makes this person's look, picture and CSS the default. */
    public function takeFrom(User $user): void
    {
        $look     = $this->looks->currentOrNew();
        $previous = $look->backgroundFile;

        $look->appearance     = $user->appearance->toArray();
        $look->messageList    = $user->messageList->toArray();
        $look->customCss      = $user->appearance->customCss;
        $look->backgroundFile = BackgroundKind::Custom === $user->appearance->backgroundKind
            ? $this->copy((string) $user->id, $user->appearance->backgroundFile, self::DIRECTORY)
            : null;

        $this->entityManager->persist($look);
        $this->entityManager->flush();
        $this->remove(self::DIRECTORY, $previous);
    }

    /** Back to plMail's own look, without CSS. */
    public function forget(): void
    {
        $look = $this->looks->current();

        if (null === $look) {
            return;
        }

        $picture = $look->backgroundFile;

        $this->entityManager->remove($look);
        $this->entityManager->flush();
        $this->remove(self::DIRECTORY, $picture);
    }

    /**
     * A new account's look: settings, message list, picture and CSS. Called
     * once it is saved, because a picture is kept under the account's id.
     */
    public function dress(User $user): void
    {
        $look = $this->looks->current();

        if (null === $look) {
            return;
        }

        $user->messageList->applyArray($look->messageList ?? []);
        $user->appearance->customCss = $look->customCss;

        $this->reset($user);
    }

    /**
     * Reset to defaults: the look and its picture. Neither the message list,
     * which has a page of its own, nor the person's CSS, which they may have
     * written themselves and which this button says nothing about.
     */
    public function reset(User $user): void
    {
        $look       = $this->looks->current();
        $appearance = $user->appearance;
        $previous   = null;

        $appearance->applyArray(new Appearance()->toArray());
        $appearance->applyArray($look->appearance ?? []);

        // No picture, or one gone from the disk: the theme's own background.
        $picture = $this->copy(self::DIRECTORY, $look?->backgroundFile, (string) $user->id);

        if (null !== $picture) {
            $previous                   = $appearance->backgroundFile;
            $appearance->backgroundFile = $picture;
            $appearance->backgroundKind = BackgroundKind::Custom;
        }

        $this->entityManager->flush();

        // Only now: until the row is saved it still names the old picture.
        $this->remove((string) $user->id, $previous);
    }

    /** The copy's name, or null when there was nothing to copy. */
    private function copy(string $from, ?string $file, string $to): ?string
    {
        $source = sprintf('%s/%s/%s', $this->backgroundDirectory, $from, (string) $file);

        if (null === $file || false === is_file($source)) {
            return null;
        }

        $directory = sprintf('%s/%s', $this->backgroundDirectory, $to);

        if (false === is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        // A name of its own: the address of a background is cached for a year.
        $name = sprintf('%s.%s', Uuid::v7()->toRfc4122(), pathinfo($file, PATHINFO_EXTENSION));

        return true === copy($source, $directory . '/' . $name) ? $name : null;
    }

    private function remove(string $directory, ?string $file): void
    {
        $path = sprintf('%s/%s/%s', $this->backgroundDirectory, $directory, (string) $file);

        if (null !== $file && true === is_file($path)) {
            unlink($path);
        }
    }
}
