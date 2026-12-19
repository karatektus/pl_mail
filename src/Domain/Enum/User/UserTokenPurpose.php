<?php

declare(strict_types=1);

namespace App\Domain\Enum\User;

/**
 * What a one-time sign-in link is for (#97). Both end on the same page, where
 * the person chooses a password; they differ in how long they last and in
 * what the page and the mail say.
 */
enum UserTokenPurpose: string
{
    /** An administrator asked this person to set up their sign-in. */
    case Invitation = 'invitation';

    /** The person, or an administrator for them, asked for a new password. */
    case PasswordReset = 'password_reset';

    /**
     * How long a link lasts: an invitation waits for somebody who may not
     * read their mail today; a reset is asked for by somebody standing at the
     * sign-in page.
     */
    public function lifetime(): \DateInterval
    {
        return match ($this) {
            self::Invitation    => new \DateInterval('P7D'),
            self::PasswordReset => new \DateInterval('PT1H'),
        };
    }
}
