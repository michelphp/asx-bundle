<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxRenderer;
use Michel\AsxBundle\AsxResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class WebController
{
    // Methods called, in order
    public static array $ran = [];

    public function __construct(private readonly AsxRenderer $asx)
    {
    }

    public function home(): Response
    {
        return $this->screenOf('home');
    }

    public function login(): Response
    {
        return $this->screenOf('login');
    }

    public function missions(): Response
    {
        return $this->screenOf('missions');
    }

    // What the controller receives
    public function show(Request $request): Response
    {
        self::$ran[] = 'show';

        return new JsonResponse(['path' => $request->getPathInfo(), 'method' => $request->getMethod(), 'query' => $request->query->all(),
            'data' => $request->request->all(), 'files' => array_keys($request->files->all())]);
    }

    public function delete(): Response
    {
        self::$ran[] = 'delete';

        return new JsonResponse('deleted');
    }

    public function save(Request $request): Response
    {
        if ($request->request->get('name', '') === '') {
            return $this->screenOf('missions', 422)->withErrors(['name' => ['Required.']]);
        }
        self::$ran[] = 'save';

        return new RedirectResponse('/missions?page=2');
    }

    // Without AsxRenderer
    public function screen(Request $request): Response
    {
        self::$ran[] = 'screen';

        return AsxResponse::page('/missions/screen', 'Screen '.$request->query->get('page', 1), 'app', ['main' => '<p>screen</p>']);
    }

    public function sso(): Response
    {
        return new RedirectResponse('https://sso.example/login');
    }

    public function export(): Response
    {
        return new Response("a;b\n", 200, ['Content-Type' => 'text/csv']);
    }

    private function screenOf(string $name, int $status = 200): Response
    {
        self::$ran[] = $name;

        return $this->asx->render('web.html.twig', ['screen' => $name], $name, ['main'], $status);
    }
}
