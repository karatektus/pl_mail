<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\SenderException;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * The reading half of SenderExceptionExtension.
 */
final readonly class SenderExceptionRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private SenderExceptionRepository $senders,
        private Security                     $security,
    ) {}

    /**
     * The signed-in user's entries for one purpose, domains first.
     *
     * @param value-of<SenderExceptionPurpose> $purpose
     *
     * @return list<SenderException>
     */
    public function entries(string $purpose): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->senders->findForUser($user, SenderExceptionPurpose::from($purpose)) : [];
    }
}
