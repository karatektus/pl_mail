<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Mail\Reaction\ConversationReactionResolver;

/**
 * Forwarding mail as .eml attachments (#1199): which message a list row
 * stands for, and putting each original onto the draft.
 *
 * The original bytes only, through MessageSource. A message whose original
 * cannot be had is left off and handed back to the caller, which says so in
 * the window, rather than attached as a reconstruction: the point of this
 * forward is the headers and the structure, and a rebuilt .eml has neither
 * while looking as if it did.
 *
 * No size ceiling, deliberately. DraftAttachmentService::MAX_BYTES is the
 * limit on what a browser may upload, and a server-side copy is not an
 * upload. Whether the result is too big to send is the sending account's
 * question, answered at send time; a message too large for it fails there
 * like any other.
 *
 * Sent as base64 like every other attachment. RFC 2046 asks for 7bit, 8bit or
 * binary on message/rfc822, but Symfony's own MessagePart encodes it as base64
 * too, and the clients that receive these (Gmail, Outlook, Thunderbird, Apple
 * Mail) open it either way. Not worth a second attachment path in the sender.
 */
final readonly class ForwardAsAttachment
{
    public const string CONTENT_TYPE = 'message/rfc822';

    /**
     * How many messages one forward may carry. Not a size limit: a bound on
     * the work one GET does, because each one may be a provider fetch.
     */
    public const int MAX_MESSAGES = 50;

    public function __construct(
        private MessageSource                $source,
        private DraftAttachmentService       $attachments,
        private MessageRepository            $messages,
        private ConversationReactionResolver $reactions,
        private MailPlacement                $placement,
    ) {
    }

    /**
     * The message a conversation row stands for: the newest one, which is
     * the one the conversation opens on and the one whose quote carries what
     * came before.
     *
     * Not a draft, which is not mail yet, and not a reaction, which the pane
     * draws on the message it reacts to rather than as a message. Out of the
     * bin when the conversation has anything outside it, as the pane does
     * with the bin closed. Null when nothing is left.
     */
    public function newestOf(MessageThread $thread): ?Message
    {
        $all = array_values(array_filter(
            $this->messages->forThreadView($thread),
            static fn (Message $message): bool => false === $message->isDraft(),
        ));

        $shown = $this->reactions->of($all)->withoutReactions($all);
        $shown = [] === $shown ? $all : $shown;

        $kept = array_values(array_filter(
            $shown,
            fn (Message $message): bool => MailPlacement::TRASH !== $this->placement->of($message),
        ));
        $kept = [] === $kept ? $shown : $kept;

        return [] === $kept ? null : $kept[array_key_last($kept)];
    }

    /**
     * Attach each original to a saved draft.
     *
     * @param list<Message> $originals
     *
     * @return list<Message> the ones whose original could not be had, in order
     */
    public function attach(array $originals, Message $draft): array
    {
        $missing = [];

        foreach ($originals as $original) {
            $bytes = $this->source->original($original);

            if (null === $bytes || '' === $bytes) {
                $missing[] = $original;

                continue;
            }

            $this->attachments->attachBytes($draft, self::filename($original), self::CONTENT_TYPE, $bytes);
        }

        return $missing;
    }

    /**
     * The subject as a file name, the way other clients name a forwarded
     * .eml, so the recipient sees what it is before opening it.
     *
     * Everything a file system or a Content-Disposition could trip on goes:
     * path separators, the characters Windows refuses, control characters.
     * Cut at 100 characters, on a character rather than a byte.
     */
    public static function filename(Message $message): string
    {
        $subject = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', (string) $message->subject);
        $subject = trim((string) preg_replace('/\s+/u', ' ', $subject), " .\t");
        $subject = mb_substr($subject, 0, 100);

        return sprintf('%s.eml', '' === $subject ? 'message' : rtrim($subject, ' .'));
    }
}
