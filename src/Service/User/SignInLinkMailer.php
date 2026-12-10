<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Domain\Enum\User\UserTokenPurpose;
use App\Entity\User\User;
use App\Service\System\SystemMail\SystemMailer;
use App\Service\System\SystemMail\SystemMailWriter;

/**
 * Mints a one-time link and mails it (#97): an invitation or a reset, as
 * SignInLinks::purposeFor() decides, from the system mail sender.
 *
 * The link is minted only when there is a sender to mail it, so asking for a
 * mail on an install without one does not end the link an administrator
 * copied a moment ago.
 */
final readonly class SignInLinkMailer
{
    public function __construct(
        private SignInLinks      $links,
        private SystemMailer     $mailer,
        private SystemMailWriter $writer,
    ) {
    }

    /** @return bool whether the mail left */
    public function send(User $user, ?User $by = null): bool
    {
        if (false === $this->mailer->isConfigured() || null === $user->email) {
            return false;
        }

        $link  = $this->links->issue($user, SignInLinks::purposeFor($user));
        $email = UserTokenPurpose::Invitation === $link->purpose
            ? $this->writer->invitation($user, $link->url, $link->expiresAt, $by)
            : $this->writer->reset($user, $link->url, $link->expiresAt);

        return $this->mailer->send($email);
    }
}
