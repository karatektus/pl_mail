<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\System\SystemMail\SystemMailer;
use Twig\Extension\RuntimeExtensionInterface;

final readonly class SystemMailRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private SystemMailer $mailer,
    ) {
    }

    public function configured(): bool
    {
        return $this->mailer->isConfigured();
    }
}
