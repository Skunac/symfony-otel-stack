<?php

namespace App\EventListener;

use App\RequestContext\RequestIdentity;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::TERMINATE)]
final readonly class RequestIdentityLogListener
{
    public function __construct(
        private RequestIdentity $identity,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $userId = $this->identity->getUserId();
        $companyId = $this->identity->getCompanyId();

        $this->logger->info(
            sprintf('request.identity enduser.id=%s company.id=%s', $userId, $companyId),
            ['enduser.id' => $userId, 'company.id' => $companyId],
        );
    }
}
