<?php

declare(strict_types=1);

namespace App\Entity\Mail;

/**
 * What a SenderException is an exception to (#1181). Each purpose is its own
 * list: trusting a sender's remote images says nothing about how its mail
 * should look on a dark pane, and the other way round.
 */
enum SenderExceptionPurpose: string
{
    /** "Always show images from …": remote images load without asking (#807). */
    case Images = 'images';

    /** "Always show … as sent": the dark reading pane leaves the mail as it was sent (#1181). */
    case AsSent = 'as_sent';
}
