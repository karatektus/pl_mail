<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `reply_all_adds(message)`: whether a message gets a Reply all button (#1139).
 *
 * The answer lives in ReplyActionsRuntime, built the first time a template
 * asks, for the reason AccountServicesExtension gives: an extension is built
 * with the Twig environment on every request, and ReplyDraftBuilder brings
 * the signature provider and the HTML sanitiser with it.
 */
final class ReplyActionsExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('reply_all_adds', [ReplyActionsRuntime::class, 'replyAllAdds']),
        ];
    }
}
