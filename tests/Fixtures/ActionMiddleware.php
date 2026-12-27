<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

// Listeners of the application: what ran, in order. Main request only: Symfony makes another one for its error page
final class ActionMiddleware
{
    public static array $ran = [];

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        self::$ran = ['request'];
    }

    // Answers by itself, as a firewall does for the login
    public function onFirewall(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        self::$ran[] = 'firewall';
        if ($event->getRequest()->getPathInfo() === '/firewall') {
            $event->setResponse(new Response('answered by the firewall'));
        }
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        self::$ran[] = 'controller event';
    }

    public function onArguments(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        self::$ran[] = 'arguments event';
        if ($event->getRequest()->getPathInfo() === '/forbidden') {
            throw new AccessDeniedHttpException();
        }
    }
}
