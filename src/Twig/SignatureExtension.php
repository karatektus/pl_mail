<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\SignatureProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `signature_map()` — every From option's signature, keyed by the From
 * selector's own "accountId|address" token.
 *
 * A function rather than a controller variable, for the reason
 * `read_receipt_decision` is one: compose/_window.html.twig is included from
 * three places (the two routes that render it, plus _dock_undo.stream and
 * _inline_undo, both of which include it `only`), and threading one more
 * variable through all of them means the next caller has to remember to. Here
 * forgetting would mean the From switch quietly stops changing the signature
 * in exactly one of the ways a user can reach the window.
 */
final class SignatureExtension extends AbstractExtension
{
    public function __construct(
        private readonly SignatureProvider $signatures,
        private readonly AccountRepository $accountRepository,
        private readonly Security          $security,
        private readonly ?SharedMailboxPreferences $shared = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('signature_map', $this->map(...)),
        ];
    }

    /**
     * `$reply` for a reply window: its From switch trades reply signatures (#695).
     *
     * @return array<string, string>
     */
    public function map(bool $reply = false): array
    {
        $user = $this->security->getUser();

        if (null === $user) {
            return [];
        }

        // Shared mailboxes too (#1004): SignatureProvider answers for them with
        // the member's own signature where they set one. Ones they may not
        // send from are never a From option, so an entry for them is unused.
        $shared = $user instanceof User && null !== $this->shared ? $this->shared->shown($user) : [];

        return $this->signatures->tokenMap([...$this->accountRepository->findForUserOrdered($user), ...$shared], $reply);
    }
}
