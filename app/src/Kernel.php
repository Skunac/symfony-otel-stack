<?php

namespace App;

use OpenTelemetry\Context\Context;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        // FrankenPHP worker mode keeps the process — and OpenTelemetry's static Context
        // stack — alive across requests. opentelemetry-auto-symfony 1.3 leaks span scopes
        // (sub-requests attach a scope but never reach kernel.terminate, so it is never
        // detached), which pollutes the Context stack. The next request's root span then
        // inherits the leaked context and requests merge into one trace. Reset the OTel
        // context to root here — this runs before the instrumented HttpKernel::handle(),
        // so each request starts from a clean root. No-op outside worker mode.
        if (class_exists(Context::class)) {
            $guard = 0;
            while (($scope = Context::storage()->scope()) !== null && $guard++ < 100) {
                $scope->detach();
            }
        }

        return parent::handle($request, $type, $catch);
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
