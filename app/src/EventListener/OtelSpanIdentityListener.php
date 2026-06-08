<?php

namespace App\EventListener;

use App\RequestContext\RequestIdentity;
use OpenTelemetry\API\Trace\Span;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

// priority 6: runs after RequestIdentityListener (priority 7) has populated the holder.
#[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
final readonly class OtelSpanIdentityListener
{
    public function __construct(private RequestIdentity $identity)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // The auto-instrumentation root span is the current span during kernel.request.
        // getUserId()/getCompanyId() fall back to 'unknown'; if instrumentation is off,
        // getCurrent() returns a non-recording span and setAttribute is a safe no-op.
        Span::getCurrent()
            ->setAttribute('enduser.id', $this->identity->getUserId())
            ->setAttribute('company.id', $this->identity->getCompanyId());
    }
}
