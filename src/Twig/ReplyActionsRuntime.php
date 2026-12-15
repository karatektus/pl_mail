<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Message;
use App\Service\Mail\ReplyDraftBuilder;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * The lazy half of ReplyActionsExtension.
 *
 * Asks ReplyDraftBuilder rather than counting addresses in the template. The
 * templates used to count To plus Cc on the original, the reader's own
 * addresses included, so the button showed for a mail that only reached the
 * reader twice and then built a plain reply. The builder is what decides who
 * a reply-all copies in; asking it is the only way the button and the draft
 * cannot disagree.
 */
final readonly class ReplyActionsRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private ReplyDraftBuilder $replies,
    ) {}

    public function replyAllAdds(Message $message): bool
    {
        return $this->replies->replyAllAdds($message);
    }
}
