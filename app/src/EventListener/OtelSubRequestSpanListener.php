<?php

namespace App\EventListener;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Works around a bug in opentelemetry-auto-symfony 1.3: it ends and detaches the request
 * span only in its kernel.terminate hook, but SUB-requests (Symfony renders error pages for
 * 4xx/5xx via HttpKernel::handle(..., SUB_REQUEST)) never reach kernel.terminate. The
 * sub-request span scope then leaks onto OpenTelemetry's Context stack. Two consequences:
 *  - under FrankenPHP worker mode the leaked context merges later requests into one trace;
 *  - the main request's terminate hook ends the leaked sub scope instead of the real root,
 *    so the root span is never exported (e.g. /api/demo/db-error showed no trace).
 *
 * End + detach the sub-request span here, at its natural boundary, so terminate finds and
 * ends the actual main root span.
 */
#[AsEventListener(event: KernelEvents::FINISH_REQUEST, priority: -1024)]
final readonly class OtelSubRequestSpanListener
{
    public function __invoke(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            return; // the main request span is closed by the auto-instrumentation's terminate hook
        }

        $span = $event->getRequest()->attributes->get(SpanInterface::class);
        if (!$span instanceof SpanInterface) {
            return;
        }

        // Only detach if the active scope really is this sub-request's span, so we never pop
        // a scope we didn't create.
        $scope = Context::storage()->scope();
        if (null !== $scope && Span::fromContext($scope->context()) === $span) {
            $scope->detach();
        }

        $span->end();
    }
}
