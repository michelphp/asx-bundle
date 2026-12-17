<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Throws, inside Symfony, the HTTP exception the gateway put on a refused request (unknown URL, method, envelope):
// Symfony renders it as any other error (error page, profiler, logs). Runs before the router (32) and the firewall (8).
final class AsxExceptionListener
{
    public function onKernelRequest(RequestEvent $event): void
    {
        $exception = $event->getRequest()->attributes->get(AsxGateway::EXCEPTION_ATTRIBUTE);
        if ($event->isMainRequest() && $exception instanceof HttpExceptionInterface) {
            throw $exception;
        }
    }
}
