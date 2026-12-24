<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * system_mail_configured(): whether plMail can mail invitations and reset
 * links (#97). A runtime, so pages that never ask do not build the mailer.
 */
final class SystemMailExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('system_mail_configured', [SystemMailRuntime::class, 'configured']),
        ];
    }
}
