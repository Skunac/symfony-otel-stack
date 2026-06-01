<?php

namespace App\EventListener;

use App\Entity\User;
use App\RequestContext\RequestIdentity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
final readonly class RequestIdentityListener
{
    public function __construct(
        private Security $security,
        private RequestIdentity $identity,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if ($user instanceof User) {
            $companyId = $user->getCompany()?->getId();
            $this->identity->set(
                (string) $user->getId(),
                $companyId !== null ? (string) $companyId : null, // user without company → unknown
            );

            return;
        }

        $this->identity->set(null, null); // unauthenticated / pre-auth → unknown
    }
}
