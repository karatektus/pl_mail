<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;

/**
 * A message as RFC 822 text: the original bytes, or, where a caller only
 * shows it, a reconstruction.
 *
 * The one place that answers "give me this message as an .eml" (#1199). Show
 * original, the /raw download, a JMAP blob, forwarding as an attachment, and
 * later archiving and export all ask here, so whether they got the real thing
 * is decided once rather than by each caller copying "raw, else rebuild".
 * That copy existed in three places before this class did.
 *
 * Two questions, kept apart on purpose:
 *
 *  - originalPath() is the message as it arrived, or null. Anything that
 *    hands the message to someone else — an attachment, an archive, an export
 *    — asks only this. A reconstruction drops the MIME structure, the HTML
 *    part and the files, and passing it on under an .eml name would say it is
 *    the mail when it is not.
 *
 *  - reconstruction() is what MessageSourceBuilder rebuilds from the stored
 *    header map and decoded body. Good enough to look at, which is the only
 *    thing it is for: the source view says when it is showing one, and a JMAP
 *    blob has to answer with something.
 *
 * Null from originalPath() is rare. Every sync path stores the original as it
 * arrives, sent mail stores what it sent, and Gmail and Microsoft fetch theirs
 * on first use (RawMessageResolver). What is left is a provider fetch that
 * failed, a Gmail account no longer connected, and drafts.
 */
final readonly class MessageSource
{
    public function __construct(
        private RawMessageResolver   $raw,
        private MessageSourceBuilder $builder,
    ) {
    }

    /** Absolute path to the original bytes, or null when there are none. */
    public function originalPath(Message $message): ?string
    {
        $path = $this->raw->absolutePathFor($message);

        if (null === $path || false === is_file($path)) {
            return null;
        }

        return $path;
    }

    /** The original bytes, or null when there are none. */
    public function original(Message $message): ?string
    {
        $path = $this->originalPath($message);

        if (null === $path) {
            return null;
        }

        $bytes = @file_get_contents($path);

        return false === $bytes ? null : $bytes;
    }

    /**
     * A rebuilt RFC 822 text, for showing only. Never pass it on as the
     * message: see the class docblock.
     */
    public function reconstruction(Message $message): string
    {
        return $this->builder->build($message);
    }
}
