<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Message;
use App\Service\Mail\LongTextBreaker;
use App\Service\Mail\MessageRender;
use App\Service\Mail\MessageRenderer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * `message_render(message)` — the safe, decided form of a message body.
 *
 * A function rather than a controller variable for the same reason
 * `message_invite` is one: the body partial is included from the conversation
 * view, the single-message pane and the print page, and threading a per-message
 * decision through all three means the next caller has to remember to. Here the
 * failure mode of forgetting is not a missing card, it is a page that loads
 * tracking pixels — so it must not be possible to forget.
 *
 * `|break_long_text` is for the print page's body, see LongTextBreaker.
 */
final class MessageRenderExtension extends AbstractExtension
{
    public function __construct(
        private readonly MessageRenderer $renderer,
        private readonly LongTextBreaker $longText,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('message_render', $this->render(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('break_long_text', $this->longText->apply(...)),
        ];
    }

    public function render(Message $message, bool $forceImages = false): MessageRender
    {
        return $this->renderer->render($message, $forceImages);
    }
}
