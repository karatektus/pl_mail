<?php

declare(strict_types=1);

namespace App\Security\Policy;

use App\Entity\User\User;
use App\Service\Policy\PolicyResolver;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses an action marked #[RequiresFeature] when the signed-in person's
 * policy has that feature off (#596).
 *
 * 403, not 404: the page exists, this person may not use it, and an app that
 * asks gets an answer it can explain. Only for a signed-in user — a public
 * booking page or a calendar feed fetched with a token has no person to ask
 * about, and the owner-side pages that create those links are the ones
 * marked.
 *
 * On kernel.controller_arguments rather than kernel.controller, because that
 * is where Symfony has the attributes of both the class and the action.
 */
final readonly class FeaturePolicySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security       $security,
        private PolicyResolver $resolver,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER_ARGUMENTS => 'onControllerArguments'];
    }

    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        /** @var list<RequiresFeature> $required */
        $required = $event->getAttributes(RequiresFeature::class);

        if ([] === $required) {
            return;
        }

        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return;
        }

        foreach ($required as $attribute) {
            if (false === $this->resolver->allows($user, $attribute->feature)) {
                throw new AccessDeniedHttpException(sprintf('The "%s" feature is switched off for this account.', $attribute->feature->value));
            }
        }
    }
}
