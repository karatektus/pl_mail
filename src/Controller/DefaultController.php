<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User\User;
use App\Service\Mail\StartMailboxResolver;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class DefaultController
{
    private ?Profiler $profiler;

    public function __construct(?Profiler $profiler)
    {
        $this->profiler = $profiler;
    }

    /**
     * Where plMail opens: after signing in, behind the logo, and at the bare
     * address. The place the person chose (#1403), which is the Inbox unless
     * they picked another, and the Inbox as well when the one they picked is
     * gone — see StartMailboxResolver.
     */
    #[Route("", 'app_default_index')]
    public function index(#[CurrentUser] ?User $user, StartMailboxResolver $startMailbox): Response
    {
        return new RedirectResponse(null === $user ? '/mail/inbox' : $startMailbox->path($user));
    }

    /**
     * @Route("/runtime.js")
     * @Template("default_runtime.js.twig")
     */
    public function runtime(): array
    {
        $this->profiler?->disable();

        return [];
    }
}
