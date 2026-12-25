<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Throws, inside Symfony, the HTTP exception the gateway put on a refused request (unknown URL, method, envelope):
// Symfony renders it as any other error (error page, profiler, logs). Runs before the router (32) and the firewall (8).
final class AsxExceptionListener
{
    public function __construct(private readonly ?AsxApiGateway $api = null)
    {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $exception = $request->attributes->get(AsxGateway::EXCEPTION_ATTRIBUTE);
        if ($exception instanceof HttpExceptionInterface) {
            throw $exception;
        }

        // Route of the API let through by the Kernel: the key was not checked
        $path = $request->getPathInfo();
        if ($this->api !== null && $this->api->isApiRoute($path) && !$this->api->isDirect($path) && !$request->attributes->has(AsxApiGateway::ATTRIBUTE)) {
            throw new NotFoundHttpException(sprintf('API route "%s" called out of the gateway (asx.api).', $path));
        }
    }
}
