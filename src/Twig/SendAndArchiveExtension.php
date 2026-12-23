<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Mail\ComposeContext;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Service\Mail\SendAndArchive;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `send_and_archive_default(message, ctx)` — what the Send pill of this
 * window does: true for Send & archive, false for Send, and null when the
 * window answers no conversation and the pill offers no Send & archive at all.
 *
 * A function rather than a controller variable for the reason
 * ComposeActionOrderExtension gives: compose/_window.html.twig is rendered on
 * four paths, two of them `only`, and strict_variables is on.
 */
final class SendAndArchiveExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security       $security,
        private readonly SendAndArchive $sendAndArchive,
    ) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('send_and_archive_default', $this->pillDefault(...))];
    }

    public function pillDefault(Message $message, ComposeContext $ctx): ?bool
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User || null === $this->sendAndArchive->conversationFor($message, $ctx, $user)) {
            return null;
        }

        return $user->sendAndArchiveByDefault;
    }
}
