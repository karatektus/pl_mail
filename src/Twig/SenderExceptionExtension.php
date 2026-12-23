<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The per-sender lists for their settings cards: `sender_exceptions('images')`
 * (#807) and `sender_exceptions('as_sent')` (#1181). The reading half is
 * SenderExceptionRuntime, for the reason SenderPictureExtension gives.
 */
final class SenderExceptionExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sender_exceptions', [SenderExceptionRuntime::class, 'entries']),
        ];
    }
}
