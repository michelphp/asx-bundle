<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxApiGateway;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ApiController
{
    // What the controller receives
    public function show(Request $request): Response
    {
        $response = new JsonResponse([
            'method' => $request->getMethod(),
            'query' => $request->query->all(),
            'body' => $request->getContent(),
            'cookies' => $request->cookies->all(),
            'key' => $request->headers->get('X-API-Key'),
            'ip' => $request->getClientIp(),
            'checked' => $request->attributes->get(AsxApiGateway::ATTRIBUTE),
        ]);
        $response->headers->setCookie(new Cookie('leak', '1'));

        return $response;
    }

    public function created(): Response
    {
        return new JsonResponse(['id' => 1], 201);
    }

    public function invalid(): Response
    {
        return new JsonResponse(['detail' => 'Invalid data', 'errors' => ['name' => 'required']], 422);
    }

    public function missing(): Response
    {
        throw new NotFoundHttpException('User not found');
    }

    public function empty(): Response
    {
        return new Response('', 204);
    }

    public function html(): Response
    {
        return new Response('<p>screen</p>');
    }

    public function redirect(): Response
    {
        return new RedirectResponse('/login');
    }

    public function file(): Response
    {
        $response = new Response('%PDF', 200, ['Content-Type' => 'application/pdf']);
        $response->headers->setCookie(new Cookie('leak', '1'));

        return $response;
    }

    public function screen(): Response
    {
        return new Response('<p>screen</p>');
    }

    public function toApi(): Response
    {
        return new RedirectResponse('/service/show');
    }
}
