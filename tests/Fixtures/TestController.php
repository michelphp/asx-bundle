<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxRenderer;
use Michel\AsxBundle\AsxResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TestController
{
    public function __construct(private readonly AsxRenderer $asx)
    {
    }

    public function home(): Response
    {
        return $this->asx->render('home.html.twig', [], 'Home');
    }

    public function detail(): Response
    {
        return $this->asx->render('home.html.twig', [], 'Detail', ['detail']);
    }

    public function save(Request $request): Response
    {
        if ($request->request->get('name', '') === '') {
            return $this->asx->render('home.html.twig', [], 'Home', ['main'], 422)
                ->withErrors(['name' => ['Required.']]);
        }

        return new RedirectResponse('/detail');
    }

    // Redirect to the address asked by the test
    public function go(Request $request): Response
    {
        return new RedirectResponse($request->query->get('to'));
    }

    // Login of another site: its path is also a route of this application
    public function sso(): Response
    {
        return new RedirectResponse('https://sso.example/detail?x=1');
    }

    public function export(): Response
    {
        return new Response("a;b\n", 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="export.csv"']);
    }

    public function ping(): Response
    {
        return new JsonResponse(['pong' => true]);
    }
}
